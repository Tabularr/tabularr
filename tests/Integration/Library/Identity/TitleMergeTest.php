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
use App\Core\Database\WriteLockTurns;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Extensions\AudioVideoExtensions;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\FilePlace;
use App\Library\Identity\LeftTitleRepository;
use App\Library\Identity\MediaIdentityPurgeRepository;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\TitleFolderName;
use App\Library\Identity\TitleFoldRepository;
use App\Library\Identity\TitleMerge;
use App\Library\Identity\TitleMergeRepository;
use App\Library\Identity\TitleMerges;
use App\Library\Owed\OwedWorkLedger;
use App\Library\TitleHistory\TitleChangeCause;
use App\Library\TitleHistory\TitleEventAction;
use App\Library\TitleHistory\TitleHistory;
use App\Library\ValueObjects\TitleMetadata;
use App\MediaManager\MediaManagerTitleListing;
use App\MediaManager\MediaManagerTitleListings;
use App\Web\PresetPreview\ShippedExtensionGroups;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Database\ReadsEveryCount;
use Tests\Support\MediaManager\MediaManagerPorts;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TitleTagStackFactory;
use Tests\Support\Library\LiveFileCounts;

/**
 * A title whose folder moved by a copy then a delete merges by itself into the title that holds
 * its files, and Split Apart gives both back. Real repositories run over a migrated database, and
 * the folders are real, because a merge asks whether the old folder's parent still answers. See
 * docs/MEDIA_IDENTITY.md "A title whose folder moved merges by itself".
 */
final class TitleMergeTest extends TestCase
{
    use \Tests\Support\AssertsResults;
    use CreatesTemporaryDirectories;
    use ReadsEveryCount;

    private const string NOW = '2026-12-14 10:00:00';
    private const string HOUR_AGO = '2026-12-14 09:00:00';
    private const string MONTH_AGO = '2026-11-14 10:00:00';

    private string $tempDir = '';
    private string $old = '';
    private string $new = '';
    private ?MainDatabase $mainDatabase = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('title-merge');
        // The old folder is gone, and the folder that held it answers with another show.
        mkdir($this->tempDir . '/lib/Series/ANIME/Other Show', 0777, true);
        mkdir($this->tempDir . '/lib/Series/ANIME-DUB/Lab Show (2020)', 0777, true);
        $this->old = $this->tempDir . '/lib/Series/ANIME/Lab Show (2020)';
        $this->new = $this->tempDir . '/lib/Series/ANIME-DUB/Lab Show (2020)';
        $this->runMigration();
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr')");
        $this->db()->exec("INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at) VALUES (1, 'keep', 'Keep', 'keep', '" . self::NOW . "', '" . self::NOW . "')");
    }

    protected function tearDown(): void
    {
        LiveFileCounts::assertKeptWhereCounted($this->mainDatabase?->getDb());
        $this->mainDatabase = null;
    }

    /** A copy found an hour before the original left is where it went, so the two merge. */
    public function testACopyThenADeleteMergesTheTitles(): void
    {
        [$old, $oldFiles] = $this->series($this->old, [1, 2], live: false);
        [$new] = $this->series($this->new, [1, 2], live: true, foundAt: self::HOUR_AGO);

        $kept = self::assertSucceeded($this->merges()->settle($oldFiles, [], self::NOW));

        self::assertSame([$this->new], $kept, 'The kept title is read again by the scan.');
        self::assertSame($new, $this->scalar("SELECT merged_into_id FROM media_titles WHERE id = $old"));
        self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id WHERE mi.media_title_id = $old"), 'The merged title holds no file row.');
        self::assertSame(4, $this->scalar("SELECT COUNT(*) FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id WHERE mi.media_title_id = $new"), 'Each episode\'s history runs from the original to the copy.');
        self::assertSame(['moved', 'moved'], $this->column("SELECT deleted_reason FROM media_files WHERE deleted_at IS NOT NULL ORDER BY id"), 'File History says the originals moved.');
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM media_title_events WHERE media_title_id = $new AND action = 2 AND other_title_id = $old AND value LIKE '%\"evidence\":\"files\"%'"));
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM media_title_events WHERE media_title_id = $old AND action = 3 AND other_title_id = $new"));
    }

    /**
     * The file that left a title is the row it had there last, also where the clock went on a second
     * between the note and the write that ended that row, and never an earlier version of it.
     */
    public function testAFileThatLeftIsTheRowItHadLastWhateverSecondItEnded(): void
    {
        [$old] = $this->series($this->old, [1], live: false);
        [$new, $files] = $this->series($this->new, [1], live: true);
        $line = RowCast::int($this->scalar('SELECT media_item_id FROM media_files WHERE id = ' . $files[0]));
        foreach ([[901, 'changed', self::HOUR_AGO], [902, 'moved', '2026-12-14 10:00:06']] as [$id, $reason, $at]) {
            self::assertTrue($this->db()->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at, deleted_reason)
                VALUES ($id, $line, '{$this->old}/Season 01/E01.mkv', 'E01.mkv', 'mkv', 5, 1, '$at', '$at', '$reason')"));
        }
        self::assertSucceeded($this->leftTitles()->note($old, $line, 902, '2026-12-14 10:00:05'));

        $left = self::assertSucceeded($this->leftTitles()->findFilesThatLeft($old));

        self::assertSame([[902, 'moved', [$new]]], array_map(static fn(array $file): array => [$file['id'], $file['reason'], $file['successors']], $left));
    }

    /**
     * What Sonarr held a title with before it let it go moves to the kept title while Sonarr holds
     * neither, and is done once Sonarr holds the kept title, which goes by that.
     */
    public function testAMergeKeepsWhatALetGoTitleWasHeldWithOnlyWhileTheKeptOneIsNotHeld(): void
    {
        foreach ([[false, 1], [true, 0]] as [$held, $rows]) {
            $this->db()->exec('DELETE FROM mediamanager_released_titles');
            [$old, $oldFiles] = $this->series($this->old . ($held ? ' h' : ''), [1, 2], live: false, hashSeed: $held ? 'held' : 'free');
            [$new] = $this->series($this->new . ($held ? ' h' : ''), [1, 2], live: true, foundAt: self::HOUR_AGO, hashSeed: $held ? 'held' : 'free');
            $this->db()->exec("DELETE FROM mediamanager_titles WHERE media_title_id = $old");
            $this->db()->exec("INSERT INTO mediamanager_released_titles (media_title_id, connection_id, service, quality_profile, released_at) VALUES ($old, 1, 'sonarr', 'HD', '" . self::NOW . "')");
            if (!$held) {
                $this->db()->exec("DELETE FROM mediamanager_titles WHERE media_title_id = $new");
            }

            self::assertSame([$this->new . ($held ? ' h' : '')], self::assertSucceeded($this->merges()->settle($oldFiles, [], self::NOW)));

            self::assertSame($rows, $this->scalar("SELECT COUNT(*) FROM mediamanager_released_titles WHERE media_title_id = $new"));
            self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM mediamanager_released_titles WHERE media_title_id = $old"));
        }
    }

    /** A folder name a task gave on purpose stays with the kept title, with which option gave it. */
    public function testAMergeKeepsWhyTheFolderNameIsKept(): void
    {
        [$old, $oldFiles] = $this->series($this->old, [1, 2], live: false);
        [$new] = $this->series($this->new, [1, 2], live: true, foundAt: self::HOUR_AGO);
        $this->db()->exec("INSERT INTO media_title_folder_choices (media_title_id, folder_name, manager_id, kept_at, reason) VALUES ($old, 'Lab Show (2020)', '', '" . self::NOW . "', 'title_length')");

        self::assertSucceeded($this->merges()->settle($oldFiles, [], self::NOW));

        self::assertSame(['title_length'], $this->column("SELECT reason FROM media_title_folder_choices WHERE media_title_id = $new"));
    }

    /** A copy that was there a month before the original left is a copy kept on purpose, so nothing merges. */
    public function testADeletedCopyKeptOnPurposeMergesNothing(): void
    {
        [$old, $oldFiles] = $this->series($this->old, [1, 2], live: false);
        $this->series($this->new, [1, 2], live: true, foundAt: self::MONTH_AGO);

        self::assertSame([], self::assertSucceeded($this->merges()->settle($oldFiles, [], self::NOW)));

        self::assertNull($this->scalar("SELECT merged_into_id FROM media_titles WHERE id = $old"));
        self::assertSame(['missing', 'missing'], $this->column('SELECT deleted_reason FROM media_files WHERE deleted_at IS NOT NULL ORDER BY id'));
    }

    /** A title whose files left with no copy anywhere was deleted, and nothing merges. */
    public function testADeletedFolderMergesNothing(): void
    {
        [$old, $oldFiles] = $this->series($this->old, [1, 2], live: false);
        $this->series($this->new, [1, 2], live: true, foundAt: self::HOUR_AGO, hashSeed: 'other');

        self::assertSame([], self::assertSucceeded($this->merges()->settle($oldFiles, [], self::NOW)));
        self::assertNull($this->scalar("SELECT merged_into_id FROM media_titles WHERE id = $old"));
    }

    /** A title whose files went to two titles merges with neither. */
    public function testFilesThatWentToTwoTitlesMergeNothing(): void
    {
        [$old, $oldFiles] = $this->series($this->old, [1, 2], live: false);
        $this->series($this->new, [1, 2], live: true, foundAt: self::HOUR_AGO);
        mkdir($this->tempDir . '/lib/Series/ANIME-SUB/Lab Show (2020)', 0777, true);
        $this->series($this->tempDir . '/lib/Series/ANIME-SUB/Lab Show (2020)', [1], live: true, foundAt: self::HOUR_AGO);

        self::assertSame([], self::assertSucceeded($this->merges()->settle($oldFiles, [], self::NOW)));
        self::assertNull($this->scalar("SELECT merged_into_id FROM media_titles WHERE id = $old"));
    }

    /**
     * An episode that was gone before the copy was made is in no copy, so it says nothing about the
     * move, whatever took it. Split Apart gives its row back with the others.
     *
     * @param string $goneAt When the episode's file left, beside the others that left at the move.
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['trashed', self::MONTH_AGO])]
    #[\PHPUnit\Framework\Attributes\TestWith(['missing', self::MONTH_AGO])]
    #[\PHPUnit\Framework\Attributes\TestWith(['trashed', '2026-12-07 09:59:59'])]
    public function testAnEpisodeGoneLongBeforeTheMoveDoesNotKeepTheTitlesApart(string $reason, string $goneAt): void
    {
        [$old, $oldFiles] = $this->series($this->old, [1, 2, 3], live: false);
        $this->leftEarlier($oldFiles[1], $reason, $goneAt);
        [$new] = $this->series($this->new, [1, 3], live: true, foundAt: self::HOUR_AGO);

        self::assertSame([$this->new], self::assertSucceeded($this->merges()->settle([$oldFiles[0], $oldFiles[2]], [], self::NOW)));
        self::assertSame($new, $this->scalar("SELECT merged_into_id FROM media_titles WHERE id = $old"));
        self::assertSame($reason, $this->scalar("SELECT deleted_reason FROM media_files WHERE id = {$oldFiles[1]}"), 'The episode did not move, and File History still says how it left.');

        self::assertSucceeded($this->merge()->split($old, TitleChangeCause::person(), true, self::NOW));
        self::assertNull($this->scalar("SELECT merged_into_id FROM media_titles WHERE id = $old"));
        self::assertSame(3, $this->scalar("SELECT COUNT(*) FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id WHERE mi.media_title_id = $old"));
        self::assertSame(2, $this->scalar("SELECT COUNT(*) FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id WHERE mi.media_title_id = $new"));
    }

    /**
     * An episode that left within 7 days of the title's last file may have left with the move, so it
     * counts, and one with no copy keeps the two apart.
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['trashed', '2026-12-12 10:00:00'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['missing', '2026-12-12 10:00:00'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['missing', '2026-12-07 10:00:00'])]
    public function testAnEpisodeThatLeftAroundTheMoveWithNoCopyKeepsTheTitlesApart(string $reason, string $goneAt): void
    {
        [$old, $oldFiles] = $this->series($this->old, [1, 2, 3], live: false);
        $this->leftEarlier($oldFiles[1], $reason, $goneAt);
        $this->series($this->new, [1, 3], live: true, foundAt: self::HOUR_AGO);

        self::assertSame([], self::assertSucceeded($this->merges()->settle([$oldFiles[0], $oldFiles[2]], [], self::NOW)));
        self::assertNull($this->scalar("SELECT merged_into_id FROM media_titles WHERE id = $old"));
    }

    /**
     * Two series can share one file, such as a special both hold. When a series lost its own
     * episodes before that file left, the one file does not show that it moved into the other.
     */
    public function testTwoSeriesThatShareOneFileDoNotMerge(): void
    {
        [$old, $oldFiles] = $this->series($this->old, [1, 2, 3], live: false, tvdbId: null);
        $this->leftEarlier($oldFiles[0], 'trashed', '2026-12-06 10:00:00');
        $this->leftEarlier($oldFiles[1], 'missing', '2026-12-06 10:00:00');
        $other = $this->tempDir . '/lib/Series/ANIME-DUB/Another Show (2021)';
        mkdir($other);
        $this->series($other, [3, 4, 5], live: true, foundAt: self::HOUR_AGO, tvdbId: 77);

        self::assertSame([], self::assertSucceeded($this->merges()->settle([$oldFiles[2]], [], self::NOW)));
        self::assertNull($this->scalar("SELECT merged_into_id FROM media_titles WHERE id = $old"));
    }

    /**
     * A series whose other episodes a person deleted 8 days before the last one moved still moved,
     * and its shared id shows it, or its folder name when it has no id.
     */
    #[\PHPUnit\Framework\Attributes\TestWith([424242, 'Renamed Show (2020)'])]
    #[\PHPUnit\Framework\Attributes\TestWith([null, 'LAB Show (2020)'])]
    public function testTheLastEpisodeOfASeriesThatLostTheOthersStillMergesIt(?int $tvdbId, string $folder): void
    {
        [$old, $oldFiles] = $this->series($this->old, [1, 2, 3], live: false, tvdbId: $tvdbId);
        $this->leftEarlier($oldFiles[0], 'trashed', '2026-12-06 10:00:00');
        $this->leftEarlier($oldFiles[1], 'trashed', '2026-12-06 10:00:00');
        $moved = $this->tempDir . '/lib/Series/ANIME-SUB/' . $folder;
        mkdir($moved, 0777, true);
        [$new] = $this->series($moved, [3], live: true, foundAt: self::HOUR_AGO, tvdbId: $tvdbId);

        self::assertSame([$moved], self::assertSucceeded($this->merges()->settle([$oldFiles[2]], [], self::NOW)));
        self::assertSame($new, $this->scalar("SELECT merged_into_id FROM media_titles WHERE id = $old"));
    }

    /** A move by hand that takes 10 days merges, because each episode is in the new folder, whenever it got there. */
    public function testASeriesMovedOverTenDaysMerges(): void
    {
        [$old, $oldFiles] = $this->series($this->old, [1, 2, 3, 4], live: false, tvdbId: null);
        $moved = $this->tempDir . '/lib/Series/ANIME-SUB/Renamed Show';
        mkdir($moved, 0777, true);
        [$new, $newFiles] = $this->series($moved, [1, 2, 3, 4], live: true, foundAt: self::HOUR_AGO, tvdbId: null);
        foreach (['2026-12-04 10:00:00', '2026-12-05 10:00:00', '2026-12-06 10:00:00'] as $index => $day) {
            $this->leftEarlier($oldFiles[$index], 'moved', $day);
            $this->db()->exec("UPDATE media_files SET created_at = datetime('$day', '-1 hour') WHERE id = {$newFiles[$index]}");
        }

        self::assertSame([$moved], self::assertSucceeded($this->merges()->settle([$oldFiles[3]], [], self::NOW)));
        self::assertSame($new, $this->scalar("SELECT merged_into_id FROM media_titles WHERE id = $old"));
    }

    /** A series of which half the files reached the new folder did not all move there. */
    public function testASeriesThatLostHalfItsFilesAtTheMoveMergesNothing(): void
    {
        [$old, $oldFiles] = $this->series($this->old, [1, 2, 3, 4], live: false);
        $this->series($this->new, [1, 2], live: true, foundAt: self::HOUR_AGO);

        self::assertSame([], self::assertSucceeded($this->merges()->settle($oldFiles, [], self::NOW)));
        self::assertNull($this->scalar("SELECT merged_into_id FROM media_titles WHERE id = $old"));
    }

    /** Two copies of one series that both stay are two titles, whatever episode one of them lost. */
    public function testTwoCopiesThatBothStayMergeNothing(): void
    {
        [$old, $oldFiles] = $this->series($this->old, [1, 2], live: true);
        $this->leftEarlier($oldFiles[1], 'trashed', self::MONTH_AGO);
        [$new] = $this->series($this->new, [1, 2], live: true, foundAt: self::HOUR_AGO);

        self::assertSame([], self::assertSucceeded($this->merges()->settle([$oldFiles[1]], [], self::NOW)));
        self::assertNull($this->scalar("SELECT merged_into_id FROM media_titles WHERE id = $old"));
        self::assertNull($this->scalar("SELECT merged_into_id FROM media_titles WHERE id = $new"));
    }

    /** A title a person trashed in Tabularr was deleted, even when a copy is elsewhere. */
    public function testATrashedTitleMergesNothing(): void
    {
        [$old] = $this->series($this->old, [1, 2], live: false, reason: 'trashed');
        $this->series($this->new, [1, 2], live: true, foundAt: self::HOUR_AGO);

        self::assertSame([], self::assertSucceeded($this->merges()->settle([], [], self::NOW)));
        self::assertNull($this->scalar("SELECT merged_into_id FROM media_titles WHERE id = $old"));
    }

    /** A subtitle Sonarr rewrote on the way has no copy, and the video files still decide the merge. */
    public function testASideFileWithoutACopyDecidesNothing(): void
    {
        [$old, $oldFiles] = $this->series($this->old, [1], live: false);
        $item = $this->itemsOf($old)[1];
        $this->file($item, $this->old . '/Lab Show - S01E01.en.srt', false, 'srt-only', self::NOW);
        [$new] = $this->series($this->new, [1], live: true, foundAt: self::HOUR_AGO);

        self::assertSucceeded($this->merges()->settle($oldFiles, [], self::NOW));
        self::assertSame($new, $this->scalar("SELECT merged_into_id FROM media_titles WHERE id = $old"));
    }

    /** A film and a series can carry one number, and a differing TheTVDB id says it is another work. */
    public function testAnotherKindOrADifferingIdMergesNothing(): void
    {
        [$old, $oldFiles] = $this->series($this->old, [1], live: false, tvdbId: 1);
        $this->series($this->new, [1], live: true, foundAt: self::HOUR_AGO, tvdbId: 2);

        self::assertSucceeded($this->merges()->settle($oldFiles, [], self::NOW));
        self::assertNull($this->scalar("SELECT merged_into_id FROM media_titles WHERE id = $old"));

        $this->db()->exec("UPDATE media_titles SET tvdb_id = 1, kind = 'movie' WHERE id != $old");
        self::assertSucceeded($this->merges()->settle([], [], self::NOW));
        self::assertNull($this->scalar("SELECT merged_into_id FROM media_titles WHERE id = $old"));
    }

    /** When the folder that held the old one does not open, its drive or share may be away, and nothing merges. */
    public function testAFolderAboveThatDoesNotAnswerMergesNothing(): void
    {
        $away = $this->tempDir . '/unplugged/Series/Lab Show (2020)';
        [$old, $oldFiles] = $this->series($away, [1], live: false);
        $this->series($this->new, [1], live: true, foundAt: self::HOUR_AGO);

        self::assertSame([], self::assertSucceeded($this->merges()->settle($oldFiles, [], self::NOW)));
        self::assertNull($this->scalar("SELECT merged_into_id FROM media_titles WHERE id = $old"));
    }

    /** A share that is away can leave its mount folder open and empty, which says nothing, so nothing merges. */
    public function testAnEmptyFolderAboveMergesNothing(): void
    {
        mkdir($this->tempDir . '/mount/Series', 0777, true);
        $away = $this->tempDir . '/mount/Series/Lab Show (2020)';
        [$old, $oldFiles] = $this->series($away, [1], live: false);
        $this->series($this->new, [1], live: true, foundAt: self::HOUR_AGO);

        self::assertSame([], self::assertSucceeded($this->merges()->settle($oldFiles, [], self::NOW)));
        self::assertNull($this->scalar("SELECT merged_into_id FROM media_titles WHERE id = $old"));
    }

    /**
     * Files whose lines went to the other title were moved there, so the old folder needs no word about
     * them, and a library folder a move emptied whole keeps no title apart from its other half.
     */
    public function testFilesThatTookTheirLinesAlongMergeTheTitleOutOfAnEmptiedLibraryFolder(): void
    {
        mkdir($this->tempDir . '/mount/Series', 0777, true);
        $away = $this->tempDir . '/mount/Series/Lab Show (2020)';
        [$old] = $this->series($away, [], live: false);
        [$new, $files] = $this->series($this->new, [1], live: true, foundAt: self::HOUR_AGO);
        $line = RowCast::int($this->scalar('SELECT media_item_id FROM media_files WHERE id = ' . $files[0]));
        $last = $this->file($line, $away . '/Season 01/E01.mkv', false, 'same1', self::MONTH_AGO, 'moved');
        self::assertSucceeded($this->leftTitles()->note($old, $line, $last, self::NOW));

        self::assertSucceeded($this->merges()->settle([], [], self::NOW));
        self::assertSame($new, $this->scalar("SELECT merged_into_id FROM media_titles WHERE id = $old"));
    }

    /**
     * A merged title keeps its gone folder, so the folder rule must not count it: when the kept
     * title's folder moves on, it is the only title of that folder name left, and keeps its id.
     */
    public function testTheFolderRuleLeavesAMergedTitleOut(): void
    {
        [$old, $oldFiles] = $this->series($this->old, [1], live: false);
        [$new] = $this->series($this->new, [1], live: true, foundAt: self::HOUR_AGO);
        self::assertSucceeded($this->merges()->settle($oldFiles, [], self::NOW));

        $elsewhere = $this->tempDir . '/lib/Series/ANIME-SUB/Lab Show (2020)';
        // A sync that still finds the old folder in a second Sonarr gives the merged title a row again.
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'sonarr-2', 'Sonarr 4K', 'sonarr')");
        $this->db()->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at) VALUES ($old, 2, 'sonarr', '8', '" . self::NOW . "', '" . self::NOW . "')");

        self::assertSame([$new], array_keys(self::assertSucceeded($this->identity()->findTitlesInFolderOfSameName($elsewhere, 'series', 424242, null))));
        self::assertSame([$new], array_keys(self::assertSucceeded($this->identity()->findHeldTitlesWithId($elsewhere, 'series', 424242, null, 5))));
        self::assertSame([$new], array_keys(self::assertSucceeded($this->identity()->findHeldTitlesInFoldersNamed(['Lab Show (2020)'], 'series'))));
    }

    /**
     * A title that moved twice is merged twice, and splitting the first merge still gives its
     * files back, although the second merge took them on to the third title.
     */
    public function testSplittingTheFirstOfTwoMergesGivesItsFilesBack(): void
    {
        $third = $this->tempDir . '/lib/Series/ANIME-SUB/Lab Show (2020)';
        mkdir($third, 0777, true);
        [$first, $firstFiles] = $this->series($this->old, [1], live: false, foundAt: self::MONTH_AGO);
        [$second, $secondFiles] = $this->series($this->new, [1], live: true, foundAt: self::HOUR_AGO);
        $firstItem = $this->itemsOf($first)[1];
        self::assertSucceeded($this->merges()->settle($firstFiles, [], self::NOW));
        self::assertSame($second, $this->scalar("SELECT merged_into_id FROM media_titles WHERE id = $first"));
        $this->db()->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "', deleted_reason = 'missing' WHERE id = {$secondFiles[0]}");
        [$third] = $this->series($third, [1], live: true, foundAt: self::NOW);
        self::assertSucceeded($this->merges()->settle([$secondFiles[0]], [], self::NOW));
        self::assertSame($third, $this->scalar("SELECT merged_into_id FROM media_titles WHERE id = $second"));

        self::assertSucceeded($this->merge()->split($first, TitleChangeCause::person(), true, self::NOW));

        self::assertSame([$firstItem], array_map('intval', $this->column("SELECT media_item_id FROM media_files WHERE id = {$firstFiles[0]}")));
    }

    /** A pair a person kept apart is never merged. */
    public function testTitlesKeptApartNeverMerge(): void
    {
        [$old, $oldFiles] = $this->series($this->old, [1], live: false);
        [$new] = $this->series($this->new, [1], live: true, foundAt: self::HOUR_AGO);
        $this->db()->exec("INSERT INTO media_title_split_choices (media_title_id, other_media_title_id, kept_apart_at) VALUES ($new, $old, '" . self::NOW . "')");

        self::assertSame([], self::assertSucceeded($this->merges()->settle($oldFiles, [], self::NOW)));
        self::assertNull($this->scalar("SELECT merged_into_id FROM media_titles WHERE id = $old"));
    }

    /** A file the scan matched while its storage listed nothing went to the folder that matched it, whenever that was found. */
    public function testAFileMatchedWhileItsStorageWasAwayMergesItsTitle(): void
    {
        [$old, $oldFiles] = $this->series($this->old, [1], live: false, reason: 'library_path_deleted');
        [$new] = $this->series($this->new, [1], live: true, foundAt: self::MONTH_AGO, hashSeed: 'changed');

        self::assertSucceeded($this->merges()->settle([], [$oldFiles[0] => $this->new], self::NOW));
        self::assertSame($new, $this->scalar("SELECT merged_into_id FROM media_titles WHERE id = $old"));
    }

    /** Sonarr listing the old title's series at a young title's folder shows the move when the files changed on the way. */
    public function testTheMediaManagerShowsAMoveWhenTheFilesChanged(): void
    {
        [$old, $oldFiles] = $this->series($this->old, [1], live: false, tvdbId: 424242);
        [$new] = $this->series($this->new, [1], live: true, foundAt: self::HOUR_AGO, hashSeed: 'changed', tvdbId: 424242);

        self::assertSucceeded($this->merges(listedAt: [$this->new])->settle($oldFiles, [], self::NOW));
        self::assertSame($new, $this->scalar("SELECT merged_into_id FROM media_titles WHERE id = $old"));
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM media_title_events WHERE action = 2 AND value LIKE '%\"evidence\":\"manager\"%'"));
    }

    /** The media manager's proof needs a young title too, so a kept copy Sonarr was pointed at later merges nothing. */
    public function testTheMediaManagerDoesNotMergeACopyKeptOnPurpose(): void
    {
        [$old, $oldFiles] = $this->series($this->old, [1], live: false, tvdbId: 424242);
        $this->series($this->new, [1], live: true, foundAt: self::MONTH_AGO, hashSeed: 'changed', tvdbId: 424242);

        self::assertSucceeded($this->merges(listedAt: [$this->new])->settle($oldFiles, [], self::NOW));
        self::assertNull($this->scalar("SELECT merged_into_id FROM media_titles WHERE id = $old"));
    }

    /**
     * When some files have a copy in a title found long ago and the rest changed, the media
     * manager listing that old title proves nothing, because its window holds for a title the
     * copies point at too.
     */
    public function testTheMediaManagerDoesNotProveAnOldTitleSomeCopiesPointAt(): void
    {
        [$old, $oldFiles] = $this->series($this->old, [1, 2], live: false, tvdbId: 424242);
        [, $newFiles] = $this->series($this->new, [1, 2], live: true, foundAt: self::MONTH_AGO, hashSeed: 'changed', tvdbId: 424242);
        $item = RowCast::int($this->scalar('SELECT media_item_id FROM media_files WHERE id = ' . $newFiles[0]));
        $this->file($item, $this->new . '/Lab Show - S01E01 copy.mkv', true, 'same1', self::HOUR_AGO);

        self::assertSucceeded($this->merges(listedAt: [$this->new])->settle($oldFiles, [], self::NOW));
        self::assertNull($this->scalar("SELECT merged_into_id FROM media_titles WHERE id = $old"));
    }

    /** What a person set on the moved title comes along, and what the kept title holds wins. */
    public function testAMergeCarriesWhatAPersonSet(): void
    {
        [$old, $oldFiles] = $this->series($this->old, [1], live: false);
        [$new] = $this->series($this->new, [1], live: true, foundAt: self::HOUR_AGO);
        $oldItem = $this->itemsOf($old)[1];
        $this->db()->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES ($old, 1, 'person', '', '" . self::MONTH_AGO . "')");
        $this->db()->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, provider_id, confirmed_at, episode_order) VALUES ($old, 'thetvdb', '424242', '" . self::MONTH_AGO . "', 'dvd')");
        $this->db()->exec("INSERT INTO media_title_metadata_choices (media_title_id, first_source, provider_language, chosen_at) VALUES ($old, 'tmdb', 'ja', '" . self::MONTH_AGO . "')");
        $this->db()->exec("INSERT INTO media_title_metadata_choices (media_title_id, first_source, chosen_at) VALUES ($new, 'thetvdb', '" . self::NOW . "')");
        $this->db()->exec("INSERT INTO media_subtitle_checks (media_item_id, subtitle_kind, subtitle_hash, video_edge_hash, video_size, check_kind, checked_at) VALUES ($oldItem, 'file', 'abc', X'00', 100, 'sync', '" . self::MONTH_AGO . "')");
        $this->db()->exec("INSERT INTO task_processed_files (task_key, media_file_id, status, updated_at) VALUES ('abcd1234', {$oldFiles[0]}, 'rejected', '" . self::MONTH_AGO . "')");

        self::assertSucceeded($this->merges()->settle($oldFiles, [], self::NOW));

        self::assertSame(['person-or-tabularr'], $this->column("SELECT 'person-or-tabularr' FROM media_title_tags WHERE media_title_id = $new AND tag_id = 1 AND source_kind IN ('person', 'tabularr')"));
        self::assertSame(['424242|dvd'], $this->column("SELECT provider_id || '|' || episode_order FROM metadataprovider_title_choices WHERE media_title_id = $new"));
        self::assertSame(['thetvdb|ja'], $this->column("SELECT first_source || '|' || provider_language FROM media_title_metadata_choices WHERE media_title_id = $new"), 'The kept title\'s own first source wins, and the language it lacked comes along.');
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM media_subtitle_checks WHERE media_item_id = ' . $this->itemsOf($new)[1]));
        self::assertSame(['rejected'], $this->column("SELECT t.status FROM task_processed_files t JOIN media_files f ON f.id = t.media_file_id WHERE f.deleted_at IS NULL"));
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM mediamanager_titles WHERE media_title_id = $new"), 'The kept title answers for the Sonarr series alone.');
        self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM mediamanager_titles WHERE media_title_id = $old"));
        self::assertGreaterThan(0, $this->scalar("SELECT COUNT(*) FROM media_title_events e JOIN media_title_events m ON m.id = e.part_of WHERE m.action = 2 AND e.media_title_id = $new"), 'The carried choices are listed under the merge.');
    }

    /** Remove Empty Titles never lists a merged title, which holds no file row, because Split Apart needs it. */
    public function testRemoveEmptyTitlesLeavesAMergedTitleAlone(): void
    {
        [$old, $oldFiles] = $this->series($this->old, [1], live: false);
        $this->series($this->new, [1], live: true, foundAt: self::HOUR_AGO);
        self::assertSucceeded($this->merges()->settle($oldFiles, [], self::NOW));

        $purge = new MediaIdentityPurgeRepository($this->mainDatabase(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
        self::assertNotContains($old, self::assertSucceeded($purge->collectTitleIdsWithoutFileRows()));
        self::assertNotContains($old, self::assertSucceeded($purge->collectTitleIdsEmptiedByMoves()));
    }

    /**
     * Split Apart gives both titles back: the files to the item they left, and each value the
     * merge gave the kept title that nobody changed since. A change made after the merge stays
     * with the kept title, and Tabularr never merges the two again.
     */
    public function testSplitApartGivesBothTitlesBack(): void
    {
        [$old, $oldFiles] = $this->series($this->old, [1, 2], live: false);
        [$new] = $this->series($this->new, [1, 2], live: true, foundAt: self::HOUR_AGO);
        $this->db()->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES ($old, 1, 'person', '', '" . self::MONTH_AGO . "')");
        $this->db()->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, provider_id, confirmed_at) VALUES ($old, 'thetvdb', '424242', '" . self::MONTH_AGO . "')");
        $this->db()->exec("INSERT INTO media_title_metadata_choices (media_title_id, first_source, chosen_at) VALUES ($old, 'tmdb', '" . self::MONTH_AGO . "')");
        $oldItems = $this->itemsOf($old);
        self::assertSucceeded($this->merges()->settle($oldFiles, [], self::NOW));
        // A person changes the carried metadata choice after the merge, which then is theirs.
        $this->db()->exec("UPDATE media_title_metadata_choices SET first_source = 'thetvdb' WHERE media_title_id = $new");

        self::assertGreaterThan(0, self::assertSucceeded($this->merge()->split($old, TitleChangeCause::person(), true, self::NOW)));

        self::assertNull($this->scalar("SELECT merged_into_id FROM media_titles WHERE id = $old"));
        self::assertSame([$oldItems[1], $oldItems[2]], array_map('intval', $this->column('SELECT media_item_id FROM media_files WHERE id IN (' . implode(', ', $oldFiles) . ') ORDER BY id')), 'Each file row is back on the item it left.');
        self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM media_title_tags WHERE media_title_id = $new AND tag_id = 1"), 'The tag the merge gave is taken back.');
        self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM metadataprovider_title_choices WHERE media_title_id = $new"), 'The match the merge gave is taken back.');
        self::assertSame(['thetvdb'], $this->column("SELECT first_source FROM media_title_metadata_choices WHERE media_title_id = $new"), 'A choice changed after the merge stays.');
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM media_title_tags WHERE media_title_id = $old AND tag_id = 1"), 'The merged title kept its own.');
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM media_title_split_choices WHERE media_title_id = $old AND other_media_title_id = $new"));
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM media_title_events WHERE media_title_id = $new AND action = 4 AND actor = 1"));

        self::assertSame([], self::assertSucceeded($this->merges()->settle([], [], self::NOW)), 'A pair a person split is never merged again.');
    }

    /**
     * The kept title gets an item, an episode, and a season for what only the merged title held,
     * and Split Apart takes back each one that is still empty. What came to them since stays: the
     * item a new file is on, and the episode Sonarr described.
     */
    public function testSplitApartRemovesTheEmptyItemsTheMergeMade(): void
    {
        [$old, $oldFiles] = $this->series($this->old, [1, 2, 3, 4], live: false);
        $secondSeason = $this->identity()->findOrCreateMediaVolume($old, 2, self::MONTH_AGO);
        $entry = (int) $this->identity()->findOrCreateMediaEntry($old, $secondSeason, 21, self::MONTH_AGO);
        $oldFiles[] = $this->file(self::assertSucceeded($this->identity()->lineOf(FilePlace::entries($old, [$entry]), self::MONTH_AGO)), $this->old . '/Lab Show - S02E21.mkv', false, 'same21', self::MONTH_AGO);
        [$new] = $this->series($this->new, [1], live: true, foundAt: self::HOUR_AGO, tvdbId: 424242);
        $emptyOfItsOwn = $this->titleItem($new);
        $itemBefore = $this->itemsOf($new)[1];
        self::assertSucceeded($this->merge()->merge($old, $new, TitleChangeCause::tabularr(), 'files', self::NOW));
        $items = $this->itemsOf($new);
        self::assertSame([1, 2, 3, 4, 21], array_keys($items), 'The merge made an item for each episode only the old title held.');
        $arrived = $this->file($items[3], $this->new . '/Lab Show - S01E03.mkv', true, 'arrived', self::NOW);
        $this->db()->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, remote_id, created_at, updated_at) SELECT id, 1, 'sonarr', '4', '" . self::NOW . "', '" . self::NOW . "' FROM media_entries WHERE media_title_id = $new AND number = 4");

        self::assertSucceeded($this->merge()->split($old, TitleChangeCause::person(), true, self::NOW));

        self::assertSame([1 => $itemBefore, 3 => $items[3]], $this->itemsOf($new), 'The item a file arrived on stays, and the empty ones are gone.');
        self::assertSame($items[3], $this->scalar("SELECT media_item_id FROM media_files WHERE id = $arrived"));
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM media_items WHERE id = $emptyOfItsOwn"), 'An empty item the merge did not make stays.');
        self::assertSame(['1', '3', '4'], $this->column("SELECT number FROM media_entries WHERE media_title_id = $new ORDER BY number"), 'The episode Sonarr described stays.');
        self::assertSame(['1'], $this->column("SELECT number FROM media_volumes WHERE media_title_id = $new"), 'The season the merge made is gone.');
        self::assertSame([1, 2, 3, 4, 21], array_keys($this->itemsOf($old)), 'The old title keeps every item of its own.');
        self::assertSame(5, $this->scalar("SELECT COUNT(*) FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id WHERE mi.media_title_id = $old"));
    }

    /**
     * A merge gives the kept title the extra the merged title held, with a line of it for the moved
     * file, and Split Apart takes the line and the extra back once the file went back.
     */
    public function testAMergeGivesTheKeptTitleTheExtraAndSplitApartTakesItBack(): void
    {
        [$old, $oldFiles] = $this->series($this->old, [1], live: false);
        $extraLine = self::assertSucceeded($this->identity()->lineOf(FilePlace::extra($old, 'featurettes/making of'), self::MONTH_AGO));
        $extraFile = $this->file($extraLine, $this->old . '/Featurettes/Making Of.mkv', false, 'extra', self::MONTH_AGO);
        [$new] = $this->series($this->new, [1], live: true, foundAt: self::HOUR_AGO);

        self::assertSucceeded($this->merge()->merge($old, $new, TitleChangeCause::tabularr(), 'files', self::NOW));

        $made = $this->rows("SELECT e.id, mi.id, mi.extra_key FROM media_title_extras e JOIN media_items mi ON mi.media_title_extra_id = e.id WHERE e.media_title_id = $new");
        self::assertCount(1, $made, 'The kept title has the extra and one line of it.');
        self::assertSame('featurettes/making of', $made[0][2]);
        self::assertSame($made[0][1], $this->scalar("SELECT media_item_id FROM media_files WHERE id = $extraFile"));

        self::assertSucceeded($this->merge()->split($old, TitleChangeCause::person(), true, self::NOW));

        self::assertSame($extraLine, $this->scalar("SELECT media_item_id FROM media_files WHERE id = $extraFile"), 'The file is back on its line.');
        self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM media_title_extras WHERE media_title_id = $new"), 'The extra the merge made is gone.');
        self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM media_items WHERE media_title_id = $new AND kind = 'extra'"));
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM media_title_extras WHERE media_title_id = $old"), 'The merged title keeps its own extra.');
    }

    /**
     * Every calculated count is right before a merge, after it, and after Split Apart, where both
     * titles have an episode in two parts, a file of two episodes, a version of a file that was
     * replaced, a subtitle that follows a video, and people credited on the title and on an episode.
     */
    public function testEveryCountIsRightAfterAMergeAndAfterSplitApart(): void
    {
        $titles = [];
        foreach ([[$this->old, 'old', false], [$this->new, 'new', true]] as [$path, $content, $live]) {
            [$title, $files] = $this->series($path, [1, 2, 3], live: $live, hashSeed: $content);
            $titles[] = $title;
            $first = $this->itemsOf($title)[1];
            $entries = array_map(intval(...), $this->column("SELECT id FROM media_entries WHERE media_title_id = $title ORDER BY number"));
            $copy = self::assertSucceeded($this->identity()->lineOf(FilePlace::entries($title, [$entries[0]], 2), self::MONTH_AGO));
            $this->file($copy, $path . '/Lab Show - S01E01 - copy.mkv', $live, $content . ' copy', self::MONTH_AGO);
            $double = self::assertSucceeded($this->identity()->lineOf(FilePlace::entries($title, [$entries[0], $entries[1]]), self::MONTH_AGO));
            $this->file($double, $path . '/Lab Show - S01E01-E02.mkv', $live, $content . ' double', self::MONTH_AGO);
            $this->file($first, $path . '/Lab Show - S01E01 - before.mkv', false, $content . ' before', self::MONTH_AGO);
            $this->db()->exec("INSERT INTO media_items (media_title_id, kind, video_item_id, created_at, updated_at) VALUES ($title, 'companion', $first, '" . self::NOW . "', '" . self::NOW . "')");
            $this->file((int) $this->db()->lastInsertRowID(), $path . '/Lab Show - S01E01.en.srt', $live, $content . ' srt', self::MONTH_AGO);
            foreach ([[$content, 'actor', null], ['both', 'director', $entries[0]], ['both', 'writer', null]] as [$person, $role, $entry]) {
                $this->db()->exec("INSERT OR IGNORE INTO people (name, created_at, updated_at) SELECT '$person', '" . self::NOW . "', '" . self::NOW . "' WHERE NOT EXISTS (SELECT 1 FROM people WHERE name = '$person')");
                $this->db()->exec('INSERT INTO ' . ($entry === null ? 'media_title_people (media_title_id' : 'media_entry_people (media_entry_id') . ', person_id, role_kind, created_at, updated_at) SELECT ' . ($entry ?? $title) . ", id, '$role', '" . self::NOW . "', '" . self::NOW . "' FROM people WHERE name = '$person'");
            }
            self::assertCount(3, $files);
        }
        $this->assertEveryCountIsRight($this->db(), 'before the merge');

        self::assertSucceeded($this->merge()->merge($titles[0], $titles[1], TitleChangeCause::person(), 'files', self::NOW));
        $this->assertEveryCountIsRight($this->db(), 'after the merge');

        self::assertSucceeded($this->merge()->split($titles[0], TitleChangeCause::person(), true, self::NOW));
        $this->assertEveryCountIsRight($this->db(), 'after Split Apart');
    }

    /** Tabularr's own split runs inside a scan, and a scan deletes no identity, so it leaves the empty items. */
    public function testASplitTabularrMakesLeavesTheItems(): void
    {
        [$old, $oldFiles] = $this->series($this->old, [1, 2], live: false);
        [$new] = $this->series($this->new, [1], live: true, foundAt: self::HOUR_AGO);
        self::assertSucceeded($this->merge()->merge($old, $new, TitleChangeCause::tabularr(), 'files', self::NOW));

        self::assertSucceeded($this->merge()->split($old, TitleChangeCause::tabularr(), false, self::NOW));

        self::assertSame([1, 2], array_keys($this->itemsOf($new)));
    }

    /**
     * When the kept title was merged on into a third one, that merge's record names the kept
     * title's items, so splitting the first merge leaves them for the second one's Split Apart.
     */
    public function testSplittingTheFirstOfTwoMergesLeavesTheItemsTheSecondNames(): void
    {
        $thirdPath = $this->tempDir . '/lib/Series/ANIME-SUB/Lab Show (2020)';
        [$first, $firstFiles] = $this->series($this->old, [1, 2], live: false);
        [$second, $secondFiles] = $this->series($this->new, [1], live: true, foundAt: self::HOUR_AGO);
        self::assertSucceeded($this->merge()->merge($first, $second, TitleChangeCause::tabularr(), 'files', self::NOW));
        $this->db()->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "', deleted_reason = 'missing' WHERE id = {$secondFiles[0]}");
        [$third] = $this->series($thirdPath, [1], live: true, foundAt: self::NOW);
        self::assertSucceeded($this->merge()->merge($second, $third, TitleChangeCause::tabularr(), 'files', self::NOW));

        self::assertSucceeded($this->merge()->split($first, TitleChangeCause::person(), true, self::NOW));
        self::assertSame([1, 2], array_keys($this->itemsOf($second)));

        self::assertSucceeded($this->merge()->split($second, TitleChangeCause::person(), true, self::NOW));
        self::assertSame([1], array_keys($this->itemsOf($third)));
        self::assertSame(2, $this->scalar("SELECT COUNT(*) FROM media_files f JOIN media_items mi ON mi.id = f.media_item_id WHERE mi.media_title_id = $first AND f.id IN (" . implode(', ', $firstFiles) . ')'), 'The second split leaves the files the first one gave back.');
        self::assertNull($this->db()->querySingle('SELECT 1 FROM pragma_foreign_key_check'));
    }

    /** Merge Again merges only a pair a person split apart, as the dialog offers it. */
    public function testMergeAgainMergesOnlyAPairAPersonSplit(): void
    {
        [$old] = $this->series($this->old, [1], live: false);
        [$new] = $this->series($this->new, [1], live: true, foundAt: self::HOUR_AGO);

        $never = $this->merge()->mergeAgain($old, $new, self::NOW);
        self::assertTrue($never->isFailure(), 'Two titles never merged are not merged again.');
        self::assertSame('These two titles were not split apart, so there is nothing to merge again.', $never->getMessage());
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM media_titles WHERE merged_into_id IS NOT NULL'));

        self::assertSucceeded($this->merge()->merge($old, $new, TitleChangeCause::tabularr(), 'files', self::NOW));
        self::assertSucceeded($this->merge()->split($old, TitleChangeCause::tabularr(), false, self::NOW));
        self::assertTrue($this->merge()->mergeAgain($old, $new, self::NOW)->isFailure(), 'A split Tabularr made is not one a person undoes.');
    }

    /** Merge Again undoes a person's split once, and lets Tabularr merge the two by itself again. */
    public function testMergeAgainUndoesAPersonsSplit(): void
    {
        [$old] = $this->series($this->old, [1], live: false);
        [$new] = $this->series($this->new, [1], live: true, foundAt: self::HOUR_AGO);
        self::assertSucceeded($this->merge()->merge($old, $new, TitleChangeCause::tabularr(), 'files', self::NOW));
        self::assertSucceeded($this->merge()->split($old, TitleChangeCause::person(), true, self::NOW));
        self::assertSucceeded($this->merge()->mergeAgain($old, $new, self::NOW));
        self::assertSame($new, $this->scalar("SELECT merged_into_id FROM media_titles WHERE id = $old"));
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM media_title_split_choices'));
        self::assertStringContainsString('were not split apart', $this->merge()->mergeAgain($old, $new, self::NOW)->getMessage(), 'A pair merged again is no longer split.');
    }

    /** A Merge Again that cannot merge keeps the two apart, so no later scan merges what a person split. */
    public function testAMergeAgainThatFailsKeepsTheTitlesApart(): void
    {
        [$old] = $this->series($this->old, [1], live: false);
        [$new] = $this->series($this->new, [1], live: true, foundAt: self::HOUR_AGO);
        self::assertSucceeded($this->merge()->merge($old, $new, TitleChangeCause::tabularr(), 'files', self::NOW));
        self::assertSucceeded($this->merge()->split($old, TitleChangeCause::person(), true, self::NOW));
        $this->file($this->itemsOf($old)[1], $this->old . '/Lab Show - S01E01.mkv', true, 'back', self::NOW);

        self::assertTrue($this->merge()->mergeAgain($old, $new, self::NOW)->isFailure());

        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM media_title_split_choices'));
    }

    /** A merged title that holds a file again is split apart by Tabularr, because the evidence that merged it is gone. */
    public function testAFileBackInTheMergedFolderSplitsTheMerge(): void
    {
        [$old, $oldFiles] = $this->series($this->old, [1], live: false);
        $this->series($this->new, [1], live: true, foundAt: self::HOUR_AGO);
        self::assertSucceeded($this->merges()->settle($oldFiles, [], self::NOW));
        $this->file($this->itemsOf($old)[1] ?? $this->titleItem($old), $this->old . '/Lab Show - S01E01.mkv', true, 'back', self::NOW);

        self::assertSucceeded($this->merges()->settle([], [], self::NOW));

        self::assertNull($this->scalar("SELECT merged_into_id FROM media_titles WHERE id = $old"));
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM media_title_split_choices'), 'Tabularr\'s own split keeps nothing apart.');
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM media_title_events WHERE action = 4 AND actor = 0"));
    }

    /**
     * Another app or a person moved the files, so the merge a library scan makes is found by that
     * scan and names its run, as a folder the scan finds renamed does, and the split it makes when a
     * file is back is the scan's own change and names its run too, so both rows lead to its log.
     */
    public function testTheMergeAndTheSplitALibraryScanMakesNameItsRun(): void
    {
        [$old, $oldFiles] = $this->series($this->old, [1], live: false);
        [$new] = $this->series($this->new, [1], live: true, foundAt: self::HOUR_AGO);
        $this->db()->exec("INSERT INTO jobs (id, task_key, status, created_at) VALUES (42, 'scan', 'running', 'now'), (43, 'scan', 'running', 'now')");

        putenv('TASK_JOB_ID=42');
        try {
            self::assertSucceeded($this->merges()->settle($oldFiles, [], self::NOW));
            $this->file($this->itemsOf($old)[1] ?? $this->titleItem($old), $this->old . '/Lab Show - S01E01.mkv', true, 'back', self::NOW);
            putenv('TASK_JOB_ID=43');
            self::assertSucceeded($this->merges()->settle([], [], self::NOW));
        } finally {
            putenv('TASK_JOB_ID');
        }

        self::assertSame(
            [[2, $new, TitleChangeCause::FOUND, 42], [3, $old, TitleChangeCause::FOUND, 42], [4, $new, TitleChangeCause::TABULARR, 43], [5, $old, TitleChangeCause::TABULARR, 43]],
            array_map(static fn(array $row): array => array_map(RowCast::int(...), $row), $this->rows('SELECT action, media_title_id, actor, job_id FROM media_title_events WHERE action IN (2, 3, 4, 5) ORDER BY id')),
        );
    }

    /**
     * A series with one episode item per number, each holding one file, and a Sonarr row. The
     * edge hash is the episode's, so a copy has the same content.
     *
     * @param list<int> $episodes
     * @return array{0: int, 1: list<int>} The title id and its file ids, in episode order.
     */
    private function series(string $path, array $episodes, bool $live, string $foundAt = self::MONTH_AGO, ?int $tvdbId = 424242, string $reason = 'missing', string $hashSeed = 'same'): array
    {
        $titleId = self::assertSucceeded($this->identity()->createTitle(new TitleMetadata($path, basename($path), null, $tvdbId, null, 'series'), $foundAt));
        $this->db()->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at) VALUES ($titleId, 1, 'sonarr', '7', '" . self::NOW . "', '" . self::NOW . "')");
        $volume = $this->identity()->findOrCreateMediaVolume($titleId, 1, $foundAt);
        $files = [];
        foreach ($episodes as $episode) {
            $entry = (int) $this->identity()->findOrCreateMediaEntry($titleId, $volume, $episode, $foundAt);
            $item = self::assertSucceeded($this->identity()->lineOf(FilePlace::entries($titleId, [$entry]), $foundAt));
            $files[] = $this->file($item, sprintf('%s/Lab Show - S01E%02d.mkv', $path, $episode), $live, $hashSeed . $episode, $foundAt, $reason);
        }

        return [$titleId, $files];
    }

    /** Makes the file leave at `$goneAt` for `$reason`, instead of at the move. */
    private function leftEarlier(int $fileId, string $reason, string $goneAt): void
    {
        $this->db()->exec("UPDATE media_files SET deleted_at = '$goneAt', deleted_reason = '$reason' WHERE id = $fileId");
    }

    private function titleItem(int $titleId): int
    {
        return self::assertSucceeded($this->identity()->lineOf(FilePlace::unidentified($titleId), self::NOW));
    }

    private function file(int $itemId, string $path, bool $live, string $content, string $foundAt, string $reason = 'missing'): int
    {
        $stmt = $this->db()->prepare(
            'INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, edge_hash, file_mtime, created_at, deleted_at, deleted_reason)
             VALUES (:item, :path, :name, :ext, 100, :hash, 1, :found, :deleted, :reason)',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':item', $itemId, SQLITE3_INTEGER);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':name', basename($path), SQLITE3_TEXT);
        $stmt->bindValue(':ext', pathinfo($path, PATHINFO_EXTENSION), SQLITE3_TEXT);
        $stmt->bindValue(':hash', md5($content, true), SQLITE3_BLOB);
        $stmt->bindValue(':found', $foundAt, SQLITE3_TEXT);
        $stmt->bindValue(':deleted', $live ? null : self::NOW, $live ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':reason', $live ? null : $reason, $live ? SQLITE3_NULL : SQLITE3_TEXT);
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

    /** @return list<list<mixed>> */
    private function rows(string $sql): array
    {
        $result = $this->db()->query($sql);
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }

    /** @param list<string> $listedAt The folders at which Sonarr lists the old title's series. */
    private function merges(array $listedAt = []): TitleMerges
    {
        $logger = self::createStub(LoggerInterface::class);
        $listing = new class ($listedAt) implements MediaManagerTitleListing {
            /** @param list<string> $listedAt */
            public function __construct(private readonly array $listedAt) {}

            public function types(): array
            {
                return ['sonarr'];
            }

            public function listsTitleAt(string $titlePath, string $folder): Result
            {
                return Result::successWithBool(in_array($folder, $this->listedAt, true));
            }

            public function holdsTitle(string $titlePath): Result
            {
                return Result::successWithBool(false);
            }
        };

        return new TitleMerges(
            new TitleMergeRepository($this->mainDatabase(), $logger, new SqliteRunnerFactory()),
            $this->merge(),
            $this->leftTitles(),
            $this->identity(),
            new AudioVideoExtensions(new ShippedExtensionGroups()),
            new TitleFolderName(FixedLibraryRegistry::of([])),
            MediaManagerPorts::router($logger),
            new MediaManagerTitleListings(['sonarr' => $listing]),
            new ResultHandler($logger),
            $logger,
        );
    }

    private function leftTitles(): LeftTitleRepository
    {
        $logger = self::createStub(LoggerInterface::class);

        return new LeftTitleRepository($this->mainDatabase(), $logger, new SqliteRunnerFactory(), new OwedWorkLedger($this->mainDatabase(), $logger, new SqliteRunnerFactory()));
    }

    private function merge(): TitleMerge
    {
        $main = $this->mainDatabase();
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        $transaction = new MediaWriteTransaction($main, $logger, $factory);

        return new TitleMerge(
            $transaction,
            new TitleMergeRepository($main, $logger, $factory),
            new TitleFoldRepository($main, $logger, $factory),
            $this->identity(),
            (new TitleTagStackFactory($main, $logger, $factory, $transaction))->changes,
            new TitleHistory($main, $logger, $factory),
            $logger,
            new WriteLockTurns(new SystemMonotonicClock()),
        );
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
        // The action numbers the triggers write.
        self::assertSame(2, TitleEventAction::Merged->value);
    }
}
