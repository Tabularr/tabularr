<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Identity;

use App\Config\Cli\RunOptions;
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
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Cleanup\BulkDeletionGuard;
use App\Library\Cleanup\LibraryDataPurger;
use App\Library\Cleanup\PurgeWorkTables;
use App\Library\Cleanup\RegenerableFileDataCleaner;
use App\Library\Cleanup\SearchIndexCompactor;
use App\Library\Cleanup\TaskFileHistoryPurge;
use App\Library\Extensions\ExtensionGroupService;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\MediaFileRemovalRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\MediaIdentityPurgeRepository;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaTitleMovePair;
use App\Library\Identity\MediaTitleMovePairRepository;
use App\Library\Identity\MediaTitleMovePairs;
use App\Library\Identity\MovedTitleFold;
use App\Library\Identity\PeopleRepository;
use App\Library\Identity\TitleFolderName;
use App\Library\Identity\TitleFoldRepository;
use App\Library\Libraries\LibraryFirstScans;
use App\Library\Scanner\ScanState;
use App\Library\ValueObjects\TitleMetadata;
use App\MediaInfo\History\MediaInfoSnapshotRepository;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskOptionApplier;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\System\KeepAsOneTitleLauncher;
use App\Tasks\System\KeepAsOneTitleSystemTask;
use App\Web\Services\MovedTitleReview;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TitleTagStackFactory;

/**
 * A move done as a copy then a delete leaves two titles, and Metadata Matches offers them as one.
 *
 * The scan records the pair once every file of the old title is missing and the new title
 * carries its folder name and id. Keep as One Title keeps the old title, with its id, tag and
 * media manager row, at the new folder, and folds the new title's files into its items. Real
 * repositories and the real purger run over a migrated database. See docs/MEDIA_IDENTITY.md
 * "A title copied then deleted is offered as a pair".
 */
final class MovedTitleFoldTest extends TestCase
{
    use \Tests\Support\Database\SharedCountsOnTheDatabase;
    use \Tests\Support\AssertsResults;
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-11-22 10:00:00';
    private const string OLD = '/media/Series/ANIME/Lab Show (2020)';
    private const string NEW = '/media/Series/ANIME-DUB/Lab Show (2020)';

    private string $tempDir = '';
    private ?MainDatabase $mainDatabase = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('moved-title-fold');
        $this->runMigration();
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr')");
        $this->db()->exec("INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at) VALUES (1, 'keep', 'Keep', 'keep', '" . self::NOW . "', '" . self::NOW . "')");
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    /** The scan that marks the old title's last file missing records the pair, once. */
    public function testTheScanThatMarksTheLastFileMissingRecordsThePair(): void
    {
        [$old, $oldFiles] = $this->series(self::OLD, 424242, [1, 2, 3, 4], live: false);
        [$new] = $this->series(self::NEW, 424242, [1, 2, 3, 4], live: true);

        self::assertSame(1, self::assertSucceeded($this->finder()->record($oldFiles, [], self::NOW)));
        self::assertSame(0, self::assertSucceeded($this->finder()->record($oldFiles, [], self::NOW)), 'A pair is recorded once.');

        $pairs = self::assertSucceeded($this->pairs()->openPage(null, 10, 0));
        self::assertCount(1, $pairs);
        self::assertSame([$old, $new], [$pairs[0]->titleId, $pairs[0]->newTitleId]);
        self::assertSame(4, $pairs[0]->missingFiles);
        self::assertSame(4, $pairs[0]->newFiles);
        self::assertSame(['Keep'], $pairs[0]->tags);
        self::assertSame(['sonarr'], $pairs[0]->managers);
    }

    /**
     * A scan that finds a file in the old title's folder again closes the pair in its stored state,
     * which the count of moved titles reads, so the top bar drops it once that scan ends.
     */
    public function testTheScanThatFindsAFileInTheOldFolderAgainClosesThePair(): void
    {
        [, $oldFiles] = $this->series(self::OLD, 424242, [1, 2, 3, 4], live: false);
        $this->series(self::NEW, 424242, [1, 2, 3, 4], live: true);
        self::assertSame(1, self::assertSucceeded($this->finder()->record($oldFiles, [], self::NOW)));
        self::assertSame(1, self::assertSucceeded($this->pairs()->countOpen()));

        $this->db()->exec('UPDATE media_files SET deleted_at = NULL, deleted_reason = NULL WHERE id = ' . $oldFiles[0]);
        self::assertSame(0, self::assertSucceeded($this->finder()->record([], [self::OLD], self::NOW)));
        self::assertSame(0, self::assertSucceeded($this->pairs()->countOpen()));
        self::assertSame(0, $this->scalar('SELECT open FROM media_title_move_pairs'));
    }

    /**
     * Moved counts files on both sides: the files the old title held when it emptied,
     * a subtitle beside its episode included, and not a version an upgrade replaced long before.
     */
    public function testBothCountsAreFiles(): void
    {
        [, $oldFiles] = $this->series(self::OLD, 424242, [1], live: false);
        $item = RowCast::int($this->scalar("SELECT media_item_id FROM media_files WHERE id = {$oldFiles[0]}"));
        $subtitle = $this->file($item, self::OLD . '/Lab Show - S01E01.en.srt', live: false);
        $upgraded = $this->file($item, self::OLD . '/Lab Show - S01E01 SD.mkv', live: false);
        $this->db()->exec("UPDATE media_files SET deleted_at = '2026-10-01 10:00:00' WHERE id = $upgraded");
        [$new] = $this->series(self::NEW, 424242, [1], live: true);
        $this->file(RowCast::int($this->scalar("SELECT mf.media_item_id FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id WHERE mi.media_title_id = $new")), self::NEW . '/Lab Show - S01E01.en.srt', live: true);
        self::assertSucceeded($this->finder()->record([...$oldFiles, $subtitle], [], self::NOW));

        $pair = self::assertSucceeded($this->pairs()->openPage(null, 10, 0))[0];

        self::assertSame([2, 2], [$pair->missingFiles, $pair->newFiles]);
    }

    /** A scan that finds the new folder after the old one emptied records the pair from the new title's side. */
    public function testTheScanThatFindsTheNewFolderRecordsThePairToo(): void
    {
        [$old] = $this->series(self::OLD, 424242, [1, 2], live: false);
        [$new] = $this->series(self::NEW, 424242, [1, 2], live: true);

        self::assertSame(1, self::assertSucceeded($this->finder()->record([], [self::NEW], self::NOW)));
        self::assertSame(1, self::assertSucceeded($this->pairs()->countOpen()));
        self::assertSame(1, self::assertSucceeded($this->pairs()->countOpen(['series'])));
        self::assertSame(0, self::assertSucceeded($this->pairs()->countOpen(['movie'])));
        self::assertNotSame($old, $new);
    }

    /**
     * A scan that changed more titles than one read takes reads them in batches, so it never
     * holds the pairs of every title at once, and a pair whose title is in the last batch is
     * still recorded.
     */
    public function testAScanOfManyTitlesReadsThemInBatchesAndFindsAPairInTheLastOne(): void
    {
        $this->db()->exec(
            'WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < ' . (MediaTitleMovePairs::SEEDS_PER_READ + 10) . ")
             INSERT INTO media_titles (title, title_path, kind, tvdb_id, created_at, updated_at)
             SELECT 'Other ' || i, '/media/Series/TV/Other ' || i, 'series', 1000 + i, '" . self::NOW . "', '" . self::NOW . "' FROM n",
        );
        $others = array_map(static fn(string $id): string => '/media/Series/TV/Other ' . $id, array_map('strval', range(1, MediaTitleMovePairs::SEEDS_PER_READ + 10)));
        [$old] = $this->series(self::OLD, 424242, [1], live: false);
        [$new] = $this->series(self::NEW, 424242, [1], live: true);
        /** @var \ArrayObject<int, int> $reads how many titles each read of the shared ids took */
        $reads = new \ArrayObject();
        $pairs = new class ($this->mainDatabase(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), $reads) extends MediaTitleMovePairRepository {
            /** @param \ArrayObject<int, int> $reads */
            public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $factory, private readonly \ArrayObject $reads)
            {
                parent::__construct($mainDatabase, $logger, $factory);
            }

            #[\Override]
            public function findTitlesSharingAnId(array $titleIds): Result
            {
                $this->reads[] = count($titleIds);

                return parent::findTitlesSharingAnId($titleIds);
            }
        };

        self::assertSame(1, self::assertSucceeded($this->finder($pairs)->record([], [...$others, self::NEW], self::NOW)));

        self::assertSame([MediaTitleMovePairs::SEEDS_PER_READ, 11], $reads->getArrayCopy());
        $recorded = self::assertSucceeded($this->pairs()->openPage(null, 10, 0));
        self::assertSame([$old, $new], [$recorded[0]->titleId, $recorded[0]->newTitleId]);
    }

    /**
     * A move between two filesystems copies and deletes file by file, so a scan during it
     * records the old files as moved. A title whose files were moved away pairs as well, and a
     * title whose files were trashed does not.
     */
    public function testATitleWhoseFilesMovedAwayPairsAndATrashedOneDoesNot(): void
    {
        [$old, $oldFiles] = $this->series(self::OLD, 424242, [1, 2], live: false);
        $this->db()->exec("UPDATE media_files SET deleted_reason = 'moved' WHERE id IN (" . implode(',', $oldFiles) . ')');
        [$new] = $this->series(self::NEW, 424242, [1, 2], live: true);
        [, $trashed] = $this->series('/media/Series/ANIME/Other (2021)', 7, [1], live: false);
        $this->db()->exec("UPDATE media_files SET deleted_reason = 'trashed' WHERE id = {$trashed[0]}");
        $this->series('/media/Series/ANIME-DUB/Other (2021)', 7, [1], live: true);

        self::assertSame(1, self::assertSucceeded($this->finder()->record([], [self::NEW, '/media/Series/ANIME-DUB/Other (2021)'], self::NOW)));

        $pairs = self::assertSucceeded($this->pairs()->openPage(null, 10, 0));
        self::assertSame([[$old, $new]], array_map(static fn(MediaTitleMovePair $pair): array => [$pair->titleId, $pair->newTitleId], $pairs));
    }

    /**
     * A library or a library path that is removed, with its folders added again at another
     * place, leaves each old title holding the tags and choices a person made, and the scan of
     * the new place makes new titles. The old title is gone by the removal of its library path,
     * so the scan that finds the new folder records the pair, Moved lists it with the
     * files the removal took, and Keep as One Title folds it.
     *
     * @return iterable<string, array{string}>
     */
    public static function removals(): iterable
    {
        yield 'a removed library path' => [DeleteReason::LIBRARY_PATH_DELETED];
        yield 'a removed library' => [DeleteReason::LIBRARY_DELETED];
    }

    #[DataProvider('removals')]
    public function testATitleWhoseLibraryPathWasRemovedPairsWithTheTitleAtItsNewPlace(string $reason): void
    {
        [$old, $oldFiles] = $this->series(self::OLD, 424242, [1, 2], live: false);
        $this->db()->exec("UPDATE media_files SET deleted_reason = '{$reason}' WHERE id IN (" . implode(',', $oldFiles) . ')');
        [$new] = $this->series(self::NEW, 424242, [1, 2], live: true);

        self::assertSame(1, self::assertSucceeded($this->finder()->record([], [self::NEW], self::NOW)));

        $pairs = self::assertSucceeded($this->pairs()->openPage(null, 10, 0));
        self::assertSame([[$old, $new]], array_map(static fn(MediaTitleMovePair $pair): array => [$pair->titleId, $pair->newTitleId], $pairs));
        self::assertSame(2, $pairs[0]->missingFiles, 'The files the removal took are the old title\'s files.');
        self::assertSame(['Keep'], $pairs[0]->tags);

        self::assertSucceeded($this->fold()->fold($pairs[0]->pairId, self::NOW));
        self::assertSame(self::NEW, $this->scalar("SELECT title_path FROM media_titles WHERE id = $old"));
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM media_title_tags WHERE media_title_id = $old"), 'The tag a person made stays with the title at its new place.');
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM media_titles'));
    }

    /**
     * A person who keeps a show in two libraries and removes one of them has not moved it. The
     * title in the library that stays was found before the removal, so it is a second copy and
     * no pair is recorded or listed, even for a pair an earlier scan recorded.
     */
    #[DataProvider('removals')]
    public function testATitleWhoseLibraryWasRemovedMakesNoPairWithACopyThatWasThereBefore(string $reason): void
    {
        [$old, $oldFiles] = $this->series(self::OLD, 424242, [1, 2], live: false);
        $this->db()->exec("UPDATE media_files SET deleted_reason = '{$reason}' WHERE id IN (" . implode(',', $oldFiles) . ')');
        [$new] = $this->series(self::NEW, 424242, [1, 2], live: true);
        $this->db()->exec("UPDATE media_titles SET created_at = '2026-11-01 08:00:00' WHERE id = $new");

        self::assertSame(0, self::assertSucceeded($this->finder()->record([], [self::NEW], self::NOW)));

        $this->db()->exec("INSERT INTO media_title_move_pairs (media_title_id, new_media_title_id, found_at) VALUES ($old, $new, '" . self::NOW . "')");
        self::assertSame([], self::assertSucceeded($this->pairs()->openPage(null, 10, 0)));
        self::assertSame(0, self::assertSucceeded($this->pairs()->countOpen(null)));
    }

    /**
     * A person who adds the new folder and scans it before removing the old library path has
     * moved the show when the scan matched every file of the old title to a file at the new
     * folder while the old folder listed nothing. The pair is recorded then and offered once
     * the removal empties the old title, although the new title was found before the removal.
     */
    #[DataProvider('removals')]
    public function testATitleWhoseEveryFileMatchedWhileAwayPairsAfterItsPathIsRemoved(string $reason): void
    {
        [$old, $oldFiles] = $this->series(self::OLD, 424242, [1, 2], live: true);
        [$new] = $this->series(self::NEW, 424242, [1, 2], live: true);
        $this->db()->exec("UPDATE media_titles SET created_at = '2026-11-01 08:00:00' WHERE id = $new");

        self::assertSame(1, self::assertSucceeded($this->finder()->record([], [self::NEW], self::NOW, [], [$oldFiles[0] => self::NEW, $oldFiles[1] => self::NEW])));
        self::assertSame(0, self::assertSucceeded($this->pairs()->countOpen(null)), 'The old title still holds its files.');

        $this->db()->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "', deleted_reason = '{$reason}' WHERE id IN (" . implode(',', $oldFiles) . ')');
        self::assertSame([], self::assertSucceeded($this->pairs()->openPage(null, 10, 0)), 'The stored state waits for the process that removed the path.');
        // The process that removed the path reads the open pairs from the files before it finishes.
        self::assertSame(1, self::assertSucceeded($this->pairs()->markOpen(self::assertSucceeded($this->pairs()->openPairIds()))));

        $pairs = self::assertSucceeded($this->pairs()->openPage(null, 10, 0));
        self::assertSame([[$old, $new]], array_map(static fn(MediaTitleMovePair $pair): array => [$pair->titleId, $pair->newTitleId], $pairs));
        self::assertSame(2, $pairs[0]->missingFiles);
    }

    /**
     * A title some of whose files matched nowhere, or whose files matched files of two titles,
     * makes no pair, because the new folder does not hold the whole of it.
     */
    public function testATitleNotEveryFileOfWhichMatchedOneTitleMakesNoPair(): void
    {
        [, $partFiles] = $this->series(self::OLD, 424242, [1, 2], live: true);
        $this->series(self::NEW, 424242, [1], live: true);
        [, $splitFiles] = $this->series('/media/Series/ANIME/Other (2021)', 7, [1, 2], live: true);
        $this->series('/media/Series/ANIME-DUB/Other (2021)', 7, [1], live: true);
        $this->series('/media/Series/ANIME-SUB/Other (2021)', 7, [2], live: true);

        self::assertSame(0, self::assertSucceeded($this->finder()->record([], [], self::NOW, [], [
            $partFiles[0] => self::NEW,
            $splitFiles[0] => '/media/Series/ANIME-DUB/Other (2021)',
            $splitFiles[1] => '/media/Series/ANIME-SUB/Other (2021)',
        ])));
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM media_title_move_pairs'));
    }

    /** A pair an earlier scan recorded without the match is marked when a later scan matches every file. */
    public function testALaterMatchMarksAPairRecordedBefore(): void
    {
        [$old, $oldFiles] = $this->series(self::OLD, 424242, [1], live: true);
        [$new] = $this->series(self::NEW, 424242, [1], live: true);
        $this->db()->exec("INSERT INTO media_title_move_pairs (media_title_id, new_media_title_id, found_at) VALUES ($old, $new, '" . self::NOW . "')");

        self::assertSame(0, self::assertSucceeded($this->finder()->record([], [], self::NOW, [], [$oldFiles[0] => self::NEW])));

        self::assertSame(1, $this->scalar("SELECT matched_while_away FROM media_title_move_pairs WHERE media_title_id = $old"));
    }

    /**
     * A title counts as gone by its most recently removed file, and a rename is no removal. A
     * title the user trashed after one earlier rename is not gone, so the scan records no pair,
     * Moved lists none recorded before, and a fold refuses it.
     */
    public function testATitleTrashedAfterOneEarlierRenameDoesNotPair(): void
    {
        [, $oldFiles] = $this->series(self::OLD, 424242, [1, 2], live: false);
        $this->db()->exec("UPDATE media_files SET deleted_reason = 'trashed' WHERE id IN (" . implode(',', $oldFiles) . ')');
        $firstItem = $this->scalar("SELECT media_item_id FROM media_files WHERE id = {$oldFiles[0]}");
        $renamed = $this->file(RowCast::int($firstItem), self::OLD . '/Lab Show - 1x01.mkv', live: false);
        $this->db()->exec("UPDATE media_files SET deleted_reason = 'renamed', deleted_at = '2026-11-01 10:00:00' WHERE id = $renamed");
        [$new] = $this->series(self::NEW, 424242, [1, 2], live: true);

        self::assertSame(0, self::assertSucceeded($this->finder()->record($oldFiles, [self::NEW], self::NOW)));

        $old = RowCast::int($this->scalar("SELECT id FROM media_titles WHERE title_path = '" . self::OLD . "'"));
        $this->db()->exec("INSERT INTO media_title_move_pairs (media_title_id, new_media_title_id, found_at) VALUES ($old, $new, '" . self::NOW . "')");
        $pairId = RowCast::int($this->db()->lastInsertRowID());
        self::assertSame(0, self::assertSucceeded($this->pairs()->countOpen()), 'A pair recorded by the earlier rule is not listed.');
        self::assertTrue($this->fold()->fold($pairId, self::NOW)->isFailure());
        self::assertSame(2, $this->scalar('SELECT COUNT(*) FROM media_titles'));
    }

    /** A title whose newest removed file went missing pairs, though an earlier file of it was trashed. */
    public function testATitleWhoseNewestRemovedFileWentMissingPairsThoughAnEarlierOneWasTrashed(): void
    {
        [, $oldFiles] = $this->series(self::OLD, 424242, [1, 2], live: false);
        $this->db()->exec("UPDATE media_files SET deleted_reason = 'trashed', deleted_at = '2026-11-01 10:00:00' WHERE id = {$oldFiles[0]}");
        $this->series(self::NEW, 424242, [1, 2], live: true);

        self::assertSame(1, self::assertSucceeded($this->finder()->record($oldFiles, [], self::NOW)));
        self::assertSame(1, self::assertSucceeded($this->pairs()->countOpen()));
    }

    /**
     * No pair without every condition: the same folder name, a shared id with none differing,
     * the same kind, and every file of the old title missing.
     */
    public function testNoPairWithoutTheSameNameIdKindAndEveryFileMissing(): void
    {
        [, $renamed] = $this->series('/media/Series/ANIME/Lab Show', 1, [1], live: false);
        $this->series('/media/Series/ANIME-DUB/Lab Show (2020)', 1, [1], live: true);
        [, $otherId] = $this->series('/media/Series/ANIME/Other (2021)', 2, [1], live: false);
        $this->series('/media/Series/ANIME-DUB/Other (2021)', 3, [1], live: true);
        [, $otherKind] = $this->series('/media/Series/ANIME/Film (2022)', 4, [1], live: false);
        $film = $this->title('/media/Movies/Film (2022)', 'movie', 4, null);
        $this->file($this->titleItem($film), '/media/Movies/Film (2022)/Film.mkv', live: true);
        [$stillLive, $partly] = $this->series('/media/Series/ANIME/Half (2023)', 5, [1, 2], live: false);
        $this->file(self::assertSucceeded($this->identity()->findOrCreateTitleItem($stillLive, 1, self::NOW)), '/media/Series/ANIME/Half (2023)/cover.jpg', live: true);
        $this->series('/media/Series/ANIME-DUB/Half (2023)', 5, [1, 2], live: true);

        self::assertSame(0, self::assertSucceeded($this->finder()->record([...$renamed, ...$otherId, ...$otherKind, ...$partly], [], self::NOW)));
        self::assertSame(0, self::assertSucceeded($this->pairs()->countOpen()));
    }

    /**
     * A folder renamed outside the app, which no media manager lists, moves every file of its title
     * to a new title at the new name. The scan that moved them records the pair, whatever the two
     * names are and though the new title carries no id yet.
     */
    public function testAFolderRenamedOutsideTheAppPairsByTheFilesThatMoved(): void
    {
        [$old, $oldFiles] = $this->series('/media/Series/ANIME/Lab Show', 424242, [1, 2], live: false);
        $this->db()->exec("UPDATE media_files SET deleted_reason = 'moved' WHERE id IN (" . implode(',', $oldFiles) . ')');
        $new = $this->title('/media/Series/ANIME/Lab Show Renamed', 'series', null, null);
        $this->file($this->titleItem($new), '/media/Series/ANIME/Lab Show Renamed/Lab Show - S01E01.mkv', live: true);
        $this->file($this->titleItem($new), '/media/Series/ANIME/Lab Show Renamed/Lab Show - S01E02.mkv', live: true);

        $moved = ['/media/Series/ANIME/Lab Show' => ['/media/Series/ANIME/Lab Show Renamed' => 2]];
        self::assertSame(1, self::assertSucceeded($this->finder()->record([], ['/media/Series/ANIME/Lab Show Renamed'], self::NOW, $moved)));

        $pairs = self::assertSucceeded($this->pairs()->openPage(null, 10, 0));
        self::assertSame([[$old, $new]], array_map(static fn(MediaTitleMovePair $pair): array => [$pair->titleId, $pair->newTitleId], $pairs));
    }

    /**
     * Files that moved pair two titles only when they are the whole of both: a folder split in
     * two, a new title holding a file that did not come from the old one, an id that differs, and
     * another kind make no pair.
     */
    public function testFilesThatMovedPairNoTitlesTheyAreNotTheWholeOf(): void
    {
        $emptied = function (string $path, ?int $tvdbId): int {
            [$title, $files] = $this->series($path, $tvdbId ?? 0, [1, 2], live: false);
            $this->db()->exec("UPDATE media_files SET deleted_reason = 'moved' WHERE id IN (" . implode(',', $files) . ')');
            if ($tvdbId === null) {
                $this->db()->exec("UPDATE media_titles SET tvdb_id = NULL WHERE id = $title");
            }

            return $title;
        };
        $holding = function (string $path, string $kind, ?int $tvdbId, int $files): void {
            $title = $this->title($path, $kind, $tvdbId, null);
            for ($n = 1; $n <= $files; $n++) {
                $this->file($this->titleItem($title), sprintf('%s/file %d.mkv', $path, $n), live: true);
            }
        };
        $emptied('/tv/Split', null);
        $holding('/tv/Split A', 'series', null, 1);
        $holding('/tv/Split B', 'series', null, 1);
        $emptied('/tv/Joined', null);
        $holding('/tv/Joined Elsewhere', 'series', null, 3);
        $emptied('/tv/Other Id', 1);
        $holding('/tv/Other Id Renamed', 'series', 2, 2);
        $emptied('/tv/Film', null);
        $holding('/movies/Film', 'movie', null, 2);

        $moved = [
            '/tv/Split'    => ['/tv/Split A' => 1, '/tv/Split B' => 1],
            '/tv/Joined'   => ['/tv/Joined Elsewhere' => 2],
            '/tv/Other Id' => ['/tv/Other Id Renamed' => 2],
            '/tv/Film'     => ['/movies/Film' => 2],
        ];
        self::assertSame(0, self::assertSucceeded($this->finder()->record([], [], self::NOW, $moved)));
        self::assertSame(0, self::assertSucceeded($this->pairs()->countOpen()));
    }

    /**
     * Keep as One Title keeps the old title at the new folder with its id, tag and media manager
     * row, each episode's item holding its missing version and its new one, and removes the
     * new title with its own rows.
     */
    public function testKeepAsOneTitleKeepsTheOldTitleAtTheNewFolder(): void
    {
        [$old, $oldFiles] = $this->series(self::OLD, 424242, [1, 2, 3, 4], live: false);
        [$new, $newFiles] = $this->series(self::NEW, 424242, [1, 2, 3, 4, 5], live: true);
        $this->db()->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES ($new, 1, 'person', '', '" . self::NOW . "')");
        self::assertSucceeded($this->finder()->record($oldFiles, [], self::NOW));
        $pairId = self::assertSucceeded($this->pairs()->openPage(null, 10, 0))[0]->pairId;
        $oldItems = $this->itemsOf($old);

        $folded = self::assertSucceeded($this->fold()->fold($pairId, self::NOW));

        self::assertInstanceOf(MediaTitleMovePair::class, $folded);
        self::assertSame(self::NEW, $this->scalar("SELECT title_path FROM media_titles WHERE id = $old"));
        self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM media_titles WHERE id = $new"), 'The new title is removed.');
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM media_titles'));
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM media_title_tags WHERE media_title_id = $old"), 'The kept title keeps its tag.');
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM mediamanager_titles WHERE media_title_id = $old"), 'The kept title keeps its media manager row.');
        self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM mediamanager_titles WHERE media_title_id = $new"));
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM media_title_move_pairs'));
        self::assertSame(9, $this->scalar('SELECT COUNT(*) FROM media_files'), 'Every version keeps its row.');
        self::assertSame(5, $this->scalar("SELECT COUNT(*) FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id WHERE mi.media_title_id = $old AND mf.deleted_at IS NULL"));
        foreach ($oldItems as $episode => $itemId) {
            self::assertSame(2, $this->scalar("SELECT COUNT(*) FROM media_files WHERE media_item_id = $itemId"), 'Episode ' . $episode . ' runs from its missing version to its new one.');
        }
        $fifth = $this->itemsOf($old)[5] ?? 0;
        self::assertGreaterThan(0, $fifth, 'An episode the old title never had gets its item there.');
        self::assertSame($newFiles[4], $this->scalar("SELECT id FROM media_files WHERE media_item_id = $fifth"));
    }

    /** A film's own item and its extra each take the new versions. */
    public function testAFilmFoldsIntoItsTitleItemAndItsExtra(): void
    {
        $old = $this->title('/media/Movies/Heat (1995)', 'movie', null, 949);
        $oldFilm = $this->titleItem($old);
        $oldTrailer = self::assertSucceeded($this->identity()->findOrCreateExtraItem($old, 'heat-trailer', self::NOW));
        $missing = [
            $this->file($oldFilm, '/media/Movies/Heat (1995)/Heat.mkv', live: false),
            $this->file($oldTrailer, '/media/Movies/Heat (1995)/Heat-trailer.mkv', live: false),
        ];
        $new = $this->title('/media/Films/Heat (1995)', 'movie', null, 949);
        $this->file($this->titleItem($new), '/media/Films/Heat (1995)/Heat.mkv', live: true);
        $this->file(self::assertSucceeded($this->identity()->findOrCreateExtraItem($new, 'heat-trailer', self::NOW)), '/media/Films/Heat (1995)/Heat-trailer.mkv', live: true);
        self::assertSucceeded($this->finder()->record($missing, [], self::NOW));

        self::assertSucceeded($this->fold()->fold(self::assertSucceeded($this->pairs()->openPage(['movie'], 10, 0))[0]->pairId, self::NOW));

        self::assertSame(2, $this->scalar("SELECT COUNT(*) FROM media_files WHERE media_item_id = $oldFilm"));
        self::assertSame(2, $this->scalar("SELECT COUNT(*) FROM media_files WHERE media_item_id = $oldTrailer"));
        self::assertSame('/media/Films/Heat (1995)', $this->scalar("SELECT title_path FROM media_titles WHERE id = $old"));
    }

    /** A pair whose old title holds a file again is no longer offered, and folding it changes nothing. */
    public function testAPairThatStoppedBeingOpenDoesNotFold(): void
    {
        [$old, $oldFiles] = $this->series(self::OLD, 424242, [1], live: false);
        [$new] = $this->series(self::NEW, 424242, [1], live: true);
        self::assertSucceeded($this->finder()->record($oldFiles, [], self::NOW));
        $pairId = self::assertSucceeded($this->pairs()->openPage(null, 10, 0))[0]->pairId;
        $this->db()->exec("UPDATE media_files SET deleted_at = NULL, deleted_reason = NULL WHERE id = {$oldFiles[0]}");

        $folded = $this->fold()->fold($pairId, self::NOW);

        self::assertTrue($folded->isFailure());
        self::assertStringContainsString('no longer offered', $folded->getMessage());
        self::assertSame(2, $this->scalar('SELECT COUNT(*) FROM media_titles'));
        self::assertSame(self::OLD, $this->scalar("SELECT title_path FROM media_titles WHERE id = $old"));
        self::assertSame(self::NEW, $this->scalar("SELECT title_path FROM media_titles WHERE id = $new"));
    }

    /**
     * A scan can move the new title to a renamed folder while the fold waits for the write lock,
     * and the kept title then takes the folder the new title holds when the transaction reads it.
     */
    public function testTheKeptTitleTakesTheFolderTheNewTitleHoldsInsideTheTransaction(): void
    {
        [$old, $oldFiles] = $this->series(self::OLD, 424242, [1, 2], live: false);
        [$new] = $this->series(self::NEW, 424242, [1, 2], live: true);
        self::assertSucceeded($this->finder()->record($oldFiles, [], self::NOW));
        $pairId = self::assertSucceeded($this->pairs()->openPage(null, 10, 0))[0]->pairId;
        $renamed = '/media/Series/ANIME-DUB/Lab Show (2020) {tvdb-424242}';
        $pairs = $this->pairsThatMoveTheNewTitleAfterTheFirstRead($new, $renamed);

        $folded = self::assertSucceeded($this->fold($pairs)->fold($pairId, self::NOW));

        self::assertSame($renamed, $this->scalar("SELECT title_path FROM media_titles WHERE id = $old"));
        self::assertSame($renamed, $folded->newTitlePath);
        self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM media_titles WHERE id = $new"));
    }

    /**
     * A scan of the new folder holds the new title's id for its whole run, so Keep as One Title
     * clicked during it waits for it as a queued job, and the scan's next file there still finds
     * its title. The job folds the pair once it runs and queues a Scan & Update of the folder.
     */
    public function testKeepAsOneTitleClickedDuringAScanOfTheNewFolderWaitsForIt(): void
    {
        [$old, $oldFiles] = $this->series(self::OLD, 424242, [1, 2], live: false);
        [$new] = $this->series(self::NEW, 424242, [1, 2], live: true);
        self::assertSucceeded($this->finder()->record($oldFiles, [], self::NOW));
        $pairId = self::assertSucceeded($this->pairs()->openPage(null, 10, 0))[0]->pairId;
        $state = new ScanState();
        $state->rememberTitleId(self::NEW, $new);
        $registry = new TaskRegistry();
        $foldKey = $registry->keyFor(KeepAsOneTitleSystemTask::class);
        $scanKey = $registry->scanKeyFor('scan-and-update');
        $launches = [];
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(static function (array $input) use (&$launches): Result {
            $launches[] = $input;

            return Result::successWithArray(['job_id' => count($launches), 'status' => 'queued', 'queued_only' => true]);
        });
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('summarizeRunningByTaskKey')->willReturn(Result::successWithArray([$scanKey => 1]));
        $logger = self::createStub(LoggerInterface::class);
        $review = new MovedTitleReview(
            $this->pairs(),
            new KeepAsOneTitleLauncher($handler, $registry, $queue, new ResultHandler($logger)),
            \Tests\Support\Web\TitleArtworkUrlsFactory::over($this->mainDatabase(), self::createStub(\App\Connections\Registry\ConnectionRegistry::class)),
            new ResultHandler($logger),
            $this->sharedCounts($this->mainDatabase(), $logger),
        );

        $notice = self::assertSucceeded($review->keepOne($pairId));

        self::assertSame('Keep as One Title waits for Scan & Update to finish, then runs. The task list shows it.', $notice);
        self::assertSame($foldKey, $launches[0]['task_key'] ?? null);
        self::assertSame(['moved_title_pair_id' => $pairId], $launches[0]['options'] ?? null);
        self::assertSame([self::NEW], $launches[0]['target_paths'] ?? null);
        $titleId = (int) $state->getCachedTitleId(self::NEW);
        $volume = $this->identity()->findOrCreateMediaVolume($titleId, 1, self::NOW);
        $entry = $volume < 1 ? null : $this->identity()->findOrCreateMediaEntry($titleId, $volume, 3, self::NOW);
        self::assertGreaterThan(0, (int) $entry, 'The scan places episode 3 on the title it holds for the folder.');

        $runOptions = new RunOptions([]);
        $taskOptions = new TaskRunOptions();
        $task = new KeepAsOneTitleSystemTask(
            $this->fold(),
            $handler,
            $registry,
            $runOptions,
            new ResultHandler($logger),
            $taskOptions,
            new TaskOptionApplier($runOptions, $taskOptions, self::createStub(ExtensionGroupService::class)),
        );
        $outcome = self::assertSucceeded($task->execute(
            new TaskExecutionContext(1, $foldKey, ['moved_title_pair_id' => $pairId], [self::NEW], null),
            self::createStub(TaskProgressReporter::class),
        ));

        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('Kept as one title at ' . self::NEW . '. Scan & Update reads it again next.', $outcome->message);
        self::assertSame(self::NEW, $this->scalar("SELECT title_path FROM media_titles WHERE id = $old"));
        self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM media_titles WHERE id = $new"));
        self::assertSame($scanKey, $launches[1]['task_key'] ?? null);
        self::assertSame([self::NEW], $launches[1]['target_paths'] ?? null);
    }

    /**
     * A tag someone added by hand to the new title and a provider choice made on it stay on the
     * kept title. A tag a connection put on the new title is left to that connection's sync, so a
     * Plex label it pulls back is not doubled.
     */
    public function testAManualTagAndAProviderChoiceOfTheNewTitleSurviveTheFold(): void
    {
        [$old, $oldFiles] = $this->series(self::OLD, 424242, [1], live: false);
        [$new] = $this->series(self::NEW, 424242, [1], live: true);
        $this->db()->exec("INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at) VALUES
            (2, 'hand', 'Hand', 'hand', '" . self::NOW . "', '" . self::NOW . "'),
            (3, 'plex', 'Plex Label', 'plex label', '" . self::NOW . "', '" . self::NOW . "')");
        $this->db()->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES
            ($new, 2, 'person', '', '2026-11-20 08:00:00'),
            ($new, 1, 'person', '', '2026-11-20 08:00:00'),
            ($new, 3, 'connection', '5', '" . self::NOW . "'),
            ($old, 3, 'connection', '5', '" . self::NOW . "')");
        $this->db()->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, provider_id, confirmed_at) VALUES
            ($new, 'tmdb', '99', '" . self::NOW . "'), ($new, 'tvdb', '1', '" . self::NOW . "'), ($old, 'tvdb', '424242', '" . self::NOW . "'), ($new, 'imdb', 'tt1', '" . self::NOW . "')");
        $this->db()->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, episode_orders_hidden_at) VALUES ($old, 'imdb', '" . self::NOW . "')");
        $this->db()->exec("UPDATE metadataprovider_title_choices SET episode_orders_hidden_at = '" . self::NOW . "' WHERE media_title_id = $new AND service = 'tmdb'");
        $this->db()->exec("INSERT INTO media_title_metadata_choices (media_title_id, first_source, provider_language, chosen_at) VALUES ($new, 'plex', 'ja-JP', '" . self::NOW . "')");
        self::assertSucceeded($this->finder()->record($oldFiles, [], self::NOW));

        self::assertSucceeded($this->fold()->fold(self::assertSucceeded($this->pairs()->openPage(null, 10, 0))[0]->pairId, self::NOW));

        self::assertSame([$old . ':plex:ja-JP'], $this->column("SELECT media_title_id || ':' || first_source || ':' || provider_language FROM media_title_metadata_choices"), 'The kept title takes the metadata choices it has none of.');
        self::assertSame(
            ['1:person', '2:tabularr', '3:connection'],
            $this->column("SELECT tag_id || ':' || source_kind FROM media_title_tags WHERE media_title_id = $old ORDER BY tag_id, source_kind"),
            'The hand tag is carried as Tabularr\'s change; the kept title keeps its own tags and the Plex label.',
        );
        self::assertSame(['2:added:tabularr'], $this->column("SELECT tag_id || ':' || change_kind || ':' || source_kind FROM runtime.title_tag_changes WHERE media_title_id = $old"));
        self::assertSame(
            ['imdb:tt1', 'tmdb:99', 'tvdb:424242'],
            $this->column("SELECT service || ':' || provider_id FROM metadataprovider_title_choices WHERE media_title_id = $old ORDER BY service"),
            'The kept title takes a choice for a provider it has none for, and keeps its own.',
        );
        self::assertSame(
            ['imdb', 'tmdb'],
            $this->column("SELECT service FROM metadataprovider_title_choices WHERE media_title_id = $old AND episode_orders_hidden_at IS NOT NULL ORDER BY service"),
            'What either title hid stays hidden.',
        );
        self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM metadataprovider_title_choices WHERE media_title_id = $new"));
    }

    /**
     * The kept title takes each part of the new title's metadata choices that it did not choose itself,
     * and keeps the parts it chose.
     */
    public function testTheKeptTitleTakesThePartsOfTheMetadataChoicesItDidNotChoose(): void
    {
        [$old, $oldFiles] = $this->series(self::OLD, 424242, [1], live: false);
        [$new] = $this->series(self::NEW, 424242, [1], live: true);
        $this->db()->exec("INSERT INTO media_title_metadata_choices (media_title_id, first_source, provider_language, certification_country, use_original_title, chosen_at) VALUES
            ($old, 'servarr', NULL, NULL, 1, '2026-11-20 08:00:00'),
            ($new, 'plex', 'ja-JP', 'JP', NULL, '" . self::NOW . "')");
        self::assertSucceeded($this->finder()->record($oldFiles, [], self::NOW));

        self::assertSucceeded($this->fold()->fold(self::assertSucceeded($this->pairs()->openPage(null, 10, 0))[0]->pairId, self::NOW));

        self::assertSame(
            [$old . ':servarr:ja-JP:JP:1'],
            $this->column("SELECT media_title_id || ':' || first_source || ':' || provider_language || ':' || certification_country || ':' || use_original_title FROM media_title_metadata_choices"),
        );
    }

    /**
     * An episode order chosen on the new title stays when the kept title chose no order and its
     * confirmed record is the one the order was chosen for, or it has none, because an order's group
     * belongs to one record. The record of an order on a title nobody confirmed is the one it matched.
     * An order chosen for another record than the kept title's confirmed one is dropped.
     */
    public function testTheKeptTitleTakesAnEpisodeOrderChosenForItsOwnRecord(): void
    {
        [$old, $oldFiles] = $this->series(self::OLD, 424242, [1], live: false);
        [$new] = $this->series(self::NEW, 424242, [1], live: true);
        $at = "'" . self::NOW . "'";
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'tmdb-1', 'TMDB', 'tmdb')");
        $this->db()->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, created_at, updated_at) VALUES
            ($new, 2, 'auto', '55', 'search', $at, $at)");
        $this->db()->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, provider_id, confirmed_at, episode_order, episode_order_group, episode_order_name, episode_order_chosen_at) VALUES
            ($old, 'same', '99', $at, NULL, NULL, NULL, NULL),
            ($new, 'same', '99', $at, 'dvd', 'g-99', 'DVD', $at),
            ($old, 'other', '77', $at, NULL, NULL, NULL, NULL),
            ($new, 'other', '99', $at, 'dvd', 'g-99', 'DVD', $at),
            ($old, 'none', NULL, NULL, NULL, NULL, NULL, NULL),
            ($new, 'none', NULL, NULL, 'absolute', NULL, 'Absolute', $at),
            ($old, 'auto', '55', $at, NULL, NULL, NULL, NULL),
            ($new, 'auto', NULL, NULL, 'dvd', 'g-55', 'DVD', $at),
            ($old, 'own', '99', $at, 'aired', NULL, 'Aired', $at),
            ($new, 'own', '99', $at, 'dvd', 'g-99', 'DVD', $at)");
        self::assertSucceeded($this->finder()->record($oldFiles, [], self::NOW));

        self::assertSucceeded($this->fold()->fold(self::assertSucceeded($this->pairs()->openPage(null, 10, 0))[0]->pairId, self::NOW));

        self::assertSame(
            ['auto:55:dvd:g-55', 'none:-:absolute:-', 'other:77:-:-', 'own:99:aired:-', 'same:99:dvd:g-99'],
            $this->column("SELECT service || ':' || COALESCE(provider_id, '-') || ':' || COALESCE(episode_order, '-') || ':' || COALESCE(episode_order_group, '-')
                             FROM metadataprovider_title_choices WHERE media_title_id = $old ORDER BY service"),
        );
    }

    /**
     * A confirmed match and a decision that the provider does not hold the title, made on the new title,
     * stay when the kept title holds no match decision, and the order the kept title chose stays with
     * them. A title hidden from Metadata Matches on the new title stays hidden.
     */
    public function testTheKeptTitleTakesAMatchDecisionWhenItHoldsNone(): void
    {
        [$old, $oldFiles] = $this->series(self::OLD, 424242, [1], live: false);
        [$new] = $this->series(self::NEW, 424242, [1], live: true);
        $at = "'" . self::NOW . "'";
        $this->db()->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, provider_id, confirmed_at, episode_order, episode_order_chosen_at, not_on_provider_at, not_on_provider_folder, hidden_at) VALUES
            ($old, 'tmdb', NULL, NULL, 'aired', $at, NULL, NULL, NULL),
            ($new, 'tmdb', '99', $at, NULL, NULL, NULL, NULL, $at),
            ($old, 'tvdb', NULL, NULL, 'dvd', $at, NULL, NULL, NULL),
            ($new, 'tvdb', NULL, NULL, NULL, NULL, $at, 'Lab Show (2020)', NULL),
            ($old, 'kept', '1', $at, NULL, NULL, NULL, NULL, NULL),
            ($new, 'kept', NULL, NULL, NULL, NULL, $at, 'Lab Show (2020)', NULL)");
        self::assertSucceeded($this->finder()->record($oldFiles, [], self::NOW));

        self::assertSucceeded($this->fold()->fold(self::assertSucceeded($this->pairs()->openPage(null, 10, 0))[0]->pairId, self::NOW));

        self::assertSame(
            ['kept:1:-:-:no', 'tmdb:99:aired:-:yes', 'tvdb:-:dvd:Lab Show (2020):no'],
            $this->column("SELECT service || ':' || COALESCE(provider_id, '-') || ':' || COALESCE(episode_order, '-') || ':' || COALESCE(not_on_provider_folder, '-')
                                  || ':' || CASE WHEN hidden_at IS NULL THEN 'no' ELSE 'yes' END
                             FROM metadataprovider_title_choices WHERE media_title_id = $old ORDER BY service"),
        );
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM metadataprovider_title_choices WHERE media_title_id = $old AND service = 'tmdb' AND confirmed_at IS NOT NULL"));
    }

    /** A match a person made for an episode of the new title stays on the same episode of the kept one, and a person's match there wins. */
    public function testAPersonsEpisodeMatchOfTheNewTitleSurvivesTheFold(): void
    {
        [$old, $oldFiles] = $this->series(self::OLD, 424242, [1, 2, 3], live: false);
        [$new] = $this->series(self::NEW, 424242, [1, 2, 3], live: true);
        $match = function (int $titleId, int $number, string $state, string $providerId): void {
            $this->db()->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, joined, created_at, updated_at)
                SELECT id, 'themoviedb', '$state', '$providerId', 1, '" . self::NOW . "', '" . self::NOW . "' FROM media_entries WHERE media_title_id = $titleId AND number = $number");
        };
        $match($new, 1, 'person', '11');
        $match($new, 2, 'person', '12');
        $match($new, 3, 'sure', '13');
        $match($old, 1, 'review', '21');
        $match($old, 2, 'person', '22');
        self::assertSucceeded($this->finder()->record($oldFiles, [], self::NOW));

        self::assertSucceeded($this->fold()->fold(self::assertSucceeded($this->pairs()->openPage(null, 10, 0))[0]->pairId, self::NOW));

        self::assertSame(
            ['1:person:11', '2:person:22'],
            $this->column("SELECT e.number || ':' || m.state || ':' || m.provider_id FROM metadataprovider_entry_matches m JOIN media_entries e ON e.id = m.media_entry_id
                WHERE e.media_title_id = $old ORDER BY e.number"),
        );
    }

    /**
     * The push a carried manual tag owes goes to the kept title's own link, the Sonarr series
     * both titles linked to, and nothing is left queued for the removed title.
     */
    public function testTheCarriedTagsPushIsQueuedForTheKeptTitlesSeries(): void
    {
        [$old, $oldFiles] = $this->series(self::OLD, 424242, [1], live: false);
        [$new] = $this->series(self::NEW, 424242, [1], live: true);
        $mapping = $this->handTagPushedToSonarr();
        $this->db()->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
            VALUES ($new, 2, 'person', '', '" . self::NOW . "')");
        self::assertSucceeded($this->finder()->record($oldFiles, [], self::NOW));

        self::assertSucceeded($this->fold()->fold(self::assertSucceeded($this->pairs()->openPage(null, 10, 0))[0]->pairId, self::NOW));

        self::assertSame(["$mapping:$old:add"], $this->column("SELECT mapping_id || ':' || media_title_id || ':' || send_operation FROM tag_mapping_titles WHERE send_state IS NOT NULL"));
        self::assertSame(['1:7'], $this->column("SELECT connection_id || ':' || remote_id FROM mediamanager_titles WHERE media_title_id = $old"));
    }

    /**
     * A link someone hid on the new title stays hidden on the kept title, so the fold queues no
     * push of the carried tag to it and the link's sync does not assert the tag there.
     */
    public function testALinkHiddenOnTheNewTitleStaysHiddenAndGetsNoPush(): void
    {
        [$old, $oldFiles] = $this->series(self::OLD, 424242, [1], live: false);
        [$new] = $this->series(self::NEW, 424242, [1], live: true);
        $mapping = $this->handTagPushedToSonarr();
        $this->db()->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
            VALUES ($new, 2, 'person', '', '" . self::NOW . "')");
        $this->db()->exec("INSERT INTO tag_mapping_exclusions (mapping_id, media_title_id, created_at) VALUES ($mapping, $new, '2026-11-20 08:00:00')");
        self::assertSucceeded($this->finder()->record($oldFiles, [], self::NOW));

        self::assertSucceeded($this->fold()->fold(self::assertSucceeded($this->pairs()->openPage(null, 10, 0))[0]->pairId, self::NOW));

        self::assertSame([], $this->column("SELECT mapping_id || ':' || media_title_id || ':' || send_operation FROM tag_mapping_titles WHERE send_state IS NOT NULL"), 'A hidden link is owed no send.');
        self::assertSame(["$mapping:2026-11-20 08:00:00"], $this->column("SELECT mapping_id || ':' || created_at FROM tag_mapping_exclusions WHERE media_title_id = $old"));
    }

    /**
     * A tag rule someone took off the new title stays off the kept title, with its reason, and an
     * exclusion the kept title already holds of the same rule stays as it is.
     */
    public function testATagRuleTakenOffTheNewTitleStaysOffTheKeptTitle(): void
    {
        [$old, $oldFiles] = $this->series(self::OLD, 424242, [1], live: false);
        [$new] = $this->series(self::NEW, 424242, [1], live: true);
        $now = self::NOW;
        $this->db()->exec("INSERT INTO tag_definitions (id, kind, name, name_normalized, created_at, updated_at)
            VALUES (7, 'rule', 'Anime', 'anime', '{$now}', '{$now}'), (8, 'rule', 'Kids', 'kids', '{$now}', '{$now}')");
        $this->db()->exec("INSERT INTO tag_definition_titles (definition_id, media_title_id, kind, dedupe_key, reason, created_at) VALUES
            (7, {$new}, 'exclusion', 'excl:7:{$new}', 'Removed on the title page', '2026-11-20 08:00:00'),
            (8, {$new}, 'exclusion', 'excl:8:{$new}', 'From the new title', '2026-11-20 08:00:00'),
            (8, {$old}, 'exclusion', 'excl:8:{$old}', 'From the kept title', '2026-11-19 08:00:00')");
        self::assertSucceeded($this->finder()->record($oldFiles, [], self::NOW));

        self::assertSucceeded($this->fold()->fold(self::assertSucceeded($this->pairs()->openPage(null, 10, 0))[0]->pairId, self::NOW));

        self::assertSame(
            ["7:excl:7:{$old}:Removed on the title page", "8:excl:8:{$old}:From the kept title"],
            $this->column("SELECT definition_id || ':' || dedupe_key || ':' || reason FROM tag_definition_titles WHERE media_title_id = {$old} AND kind = 'exclusion' ORDER BY definition_id"),
        );
    }

    /**
     * A folder name someone keeps on purpose on the new title stays kept on the kept title,
     * which takes that folder, and a keep the kept title holds wins.
     */
    public function testAFolderNameKeptOnTheNewTitleStaysKept(): void
    {
        [$old, $oldFiles] = $this->series(self::OLD, 424242, [1], live: false);
        [$new] = $this->series(self::NEW, 424242, [1], live: true);
        $this->db()->exec("INSERT INTO media_title_folder_choices (media_title_id, folder_name, manager_id, kept_at)
            VALUES ($new, 'Lab Show (2020)', 'tvdb-424242', '2026-11-20 08:00:00')");
        self::assertSucceeded($this->finder()->record($oldFiles, [], self::NOW));

        self::assertSucceeded($this->fold()->fold(self::assertSucceeded($this->pairs()->openPage(null, 10, 0))[0]->pairId, self::NOW));

        self::assertSame(
            ['Lab Show (2020):tvdb-424242:2026-11-20 08:00:00'],
            $this->column("SELECT folder_name || ':' || manager_id || ':' || kept_at FROM media_title_folder_choices WHERE media_title_id = $old"),
        );
    }

    /** A write after the files moved that fails fails the fold, which leaves both titles as they were. */
    public function testAWriteThatFailsAfterTheMoveFoldsNothing(): void
    {
        [$old, $oldFiles] = $this->series(self::OLD, 424242, [1], live: false);
        [$new] = $this->series(self::NEW, 424242, [1], live: true);
        $newItem = $this->itemsOf($new)[1];
        $this->db()->exec("CREATE TRIGGER refuse_purge BEFORE DELETE ON media_titles BEGIN SELECT RAISE(ABORT, 'refused'); END");
        self::assertSucceeded($this->finder()->record($oldFiles, [], self::NOW));

        self::assertTrue($this->fold()->fold(self::assertSucceeded($this->pairs()->openPage(null, 10, 0))[0]->pairId, self::NOW)->isFailure());

        self::assertSame(self::OLD, $this->scalar("SELECT title_path FROM media_titles WHERE id = $old"));
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM media_files WHERE media_item_id = $newItem"), 'The moved file went back to its own item.');
    }

    /** Tag 2, Hand, pushed to the Sonarr connection as its tag 5. Returns the mapping id. */
    private function handTagPushedToSonarr(): int
    {
        $this->db()->exec("INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at) VALUES (2, 'hand', 'Hand', 'hand', '" . self::NOW . "', '" . self::NOW . "')");
        $this->db()->exec("INSERT INTO tag_mappings (id, connection_id, remote_key, remote_name, direction, tag_id, created_at, updated_at)
            VALUES (10, 1, '5', 'hand', 'bidirectional', 2, '" . self::NOW . "', '" . self::NOW . "')");
        // Sonarr has read each series, so a change to a title's tags is compared and sent.
        $this->db()->exec("INSERT INTO tag_connection_items (connection_id, media_title_id, remote_item_id, tags_read_at)
            SELECT connection_id, media_title_id, remote_id, '" . self::NOW . "' FROM mediamanager_titles WHERE connection_id = 1");

        return 10;
    }

    /** Keep Both stops offering the pair, and a later scan does not offer it again. */
    public function testKeepBothStopsOfferingThePair(): void
    {
        [, $oldFiles] = $this->series(self::OLD, 424242, [1], live: false);
        $this->series(self::NEW, 424242, [1], live: true);
        self::assertSucceeded($this->finder()->record($oldFiles, [], self::NOW));
        $pairId = self::assertSucceeded($this->pairs()->openPage(null, 10, 0))[0]->pairId;

        self::assertSame(1, self::assertSucceeded($this->pairs()->keepApart($pairId, self::NOW)));
        self::assertSucceeded($this->finder()->record($oldFiles, [self::NEW], self::NOW));

        self::assertSame(0, self::assertSucceeded($this->pairs()->countOpen()));
        self::assertNull(self::assertSucceeded($this->pairs()->findOpen($pairId)));
    }

    /**
     * A series with one episode item per number, each holding one file, and a Sonarr row.
     *
     * @param list<int> $episodes
     * @return array{0: int, 1: list<int>} The title id and its file ids, in episode order.
     */
    private function series(string $path, int $tvdbId, array $episodes, bool $live): array
    {
        $titleId = $this->title($path, 'series', $tvdbId, null);
        if (!$live) {
            $this->db()->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES ($titleId, 1, 'person', '', '" . self::NOW . "')");
        }
        $this->db()->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at) VALUES ($titleId, 1, 'sonarr', '7', '" . self::NOW . "', '" . self::NOW . "')");
        $volume = $this->identity()->findOrCreateMediaVolume($titleId, 1, self::NOW);
        $files = [];
        foreach ($episodes as $episode) {
            $entry = (int) $this->identity()->findOrCreateMediaEntry($titleId, $volume, $episode, self::NOW);
            $item = self::assertSucceeded($this->identity()->findOrCreateEntryItem($titleId, [$entry], 1, self::NOW));
            $files[] = $this->file($item, sprintf('%s/Lab Show - S01E%02d.mkv', $path, $episode), $live);
        }

        return [$titleId, $files];
    }

    private function title(string $path, string $kind, ?int $tvdbId, ?int $tmdbId): int
    {
        return self::assertSucceeded($this->identity()->createTitle(new TitleMetadata($path, basename($path), null, $tvdbId, $tmdbId, $kind), self::NOW));
    }

    private function titleItem(int $titleId): int
    {
        return self::assertSucceeded($this->identity()->findOrCreateTitleItem($titleId, 1, self::NOW));
    }

    private function file(int $itemId, string $path, bool $live): int
    {
        $stmt = $this->db()->prepare(
            "INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at, deleted_reason)
             VALUES (:item, :path, :name, :ext, 100, 1, :now, :deleted, :reason)",
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':item', $itemId, SQLITE3_INTEGER);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':name', basename($path), SQLITE3_TEXT);
        $stmt->bindValue(':ext', pathinfo($path, PATHINFO_EXTENSION), SQLITE3_TEXT);
        $stmt->bindValue(':now', self::NOW, SQLITE3_TEXT);
        $stmt->bindValue(':deleted', $live ? null : self::NOW, $live ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':reason', $live ? null : 'missing', $live ? SQLITE3_NULL : SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());

        return (int) $this->db()->lastInsertRowID();
    }

    /** @return array<int, int> Each episode number's item on the title. */
    private function itemsOf(int $titleId): array
    {
        $items = [];
        $rows = $this->db()->query("SELECT me.number, mei.media_item_id FROM media_entry_items mei JOIN media_entries me ON me.id = mei.media_entry_id WHERE mei.media_title_id = $titleId");
        self::assertNotFalse($rows);
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $items[RowCast::int($row['number'] ?? null)] = RowCast::int($row['media_item_id'] ?? null);
        }

        return $items;
    }

    private function scalar(string $sql): mixed
    {
        return $this->db()->querySingle($sql);
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        $rows = $this->db()->query($sql);
        self::assertNotFalse($rows);
        $values = [];
        while (($row = $rows->fetchArray(SQLITE3_NUM)) !== false) {
            $values[] = RowCast::string($row[0] ?? null);
        }

        return $values;
    }

    private function finder(?MediaTitleMovePairRepository $pairs = null): MediaTitleMovePairs
    {
        $logger = self::createStub(LoggerInterface::class);

        return new MediaTitleMovePairs(
            $pairs ?? $this->pairs(),
            $this->identity(),
            new MediaFileRepository($this->mainDatabase(), $logger, new SqliteRunnerFactory()),
            $logger,
            new TitleFolderName(FixedLibraryRegistry::of([])),
        );
    }

    private function fold(?MediaTitleMovePairRepository $pairs = null): MovedTitleFold
    {
        $logger = self::createStub(LoggerInterface::class);

        return new MovedTitleFold(
            $pairs ?? $this->pairs(),
            new TitleFoldRepository($this->mainDatabase(), $logger, new SqliteRunnerFactory()),
            $this->identity(),
            $this->purger(),
            (new TitleTagStackFactory($this->mainDatabase(), $logger, new SqliteRunnerFactory(), new MediaWriteTransaction($this->mainDatabase(), $logger, new SqliteRunnerFactory())))->changes,
            $logger,
        );
    }

    private function purger(): LibraryDataPurger
    {
        $main = $this->mainDatabase();
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        $cleaner = self::createStub(RegenerableFileDataCleaner::class);
        $cleaner->method('purgeForDeletedRows')->willReturn(Result::successWithArray(['mediainfo' => 0, 'mediamanager' => 0, 'mediaserver' => 0]));
        $history = self::createStub(TaskFileHistoryPurge::class);
        $history->method('deleteLastRunByMediaFileIds')->willReturn(Result::successWithInt(0));
        $history->method('deleteJobFilesByMediaFileIds')->willReturn(Result::successWithInt(0));
        $config = self::createStub(Config::class);

        return new LibraryDataPurger(
            new MediaFileScopeRepository($main, $logger, $factory),
            new MediaFileRemovalRepository($main, $logger, $factory),
            new MediaIdentityPurgeRepository($main, $logger, $factory),
            new PeopleRepository($main, $factory, $logger),
            new MediaWriteTransaction($main, $logger, $factory),
            $cleaner,
            new MediaFileEventRepository($main, $factory, $logger),
            $history,
            new MediaInfoSnapshotRepository($main, $factory, $logger),
            new SearchIndexCompactor($main, $factory, new ResultHandler($logger), $logger),
            new BulkDeletionGuard($config),
            new LibraryFirstScans($main, $factory, $logger, ProbeGuardFactory::probesEverything()),
            new ResultHandler($logger),
            $logger,
            new PurgeWorkTables($main, $factory, $logger),
        );
    }

    private function pairs(): MediaTitleMovePairRepository
    {
        return new MediaTitleMovePairRepository($this->mainDatabase(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
    }

    /** A pair repository whose first read is followed by a scan moving the new title to `$folder`. */
    private function pairsThatMoveTheNewTitleAfterTheFirstRead(int $newTitleId, string $folder): MediaTitleMovePairRepository
    {
        $move = function () use ($newTitleId, $folder): void {
            self::assertSame(1, self::assertSucceeded($this->identity()->moveTitleToPath($newTitleId, $folder, self::NOW)));
        };

        return new class ($this->mainDatabase(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), $move) extends MediaTitleMovePairRepository {
            private int $reads = 0;

            public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $factory, private readonly \Closure $afterFirstRead)
            {
                parent::__construct($mainDatabase, $logger, $factory);
            }

            #[\Override]
            public function findOpen(int $pairId): Result
            {
                $read = parent::findOpen($pairId);
                if (++$this->reads === 1) {
                    ($this->afterFirstRead)();
                }

                return $read;
            }
        };
    }

    private function identity(): MediaIdentityRepository
    {
        return new MediaIdentityRepository($this->mainDatabase(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
    }

    private function db(): SqliteConnection
    {
        return $this->mainDatabase()->getDb();
    }

    private function mainDatabase(): MainDatabase
    {
        if ($this->mainDatabase === null) {
            $config = self::createStub(Config::class);
            $config->method('getDbDir')->willReturn($this->tempDir);
            $this->mainDatabase = new MainDatabase(new SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        }

        return $this->mainDatabase;
    }

    private function runMigration(): void
    {
        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $this->mainDatabase(),
            self::createStub(LoggerInterface::class),
            $taskDb,
            $cacheDb,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
    }
}
