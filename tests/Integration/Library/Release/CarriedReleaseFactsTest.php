<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Release;

use App\Core\Utils\Cast;
use App\Library\Cleanup\LibraryDataPurger;
use App\Library\Cleanup\RegenerableFileDataCleaner;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Release\MediaFileReleaseRepository;
use App\Library\Release\ReleaseFactsParser;
use App\Library\Release\ReleaseNameHistory;
use App\Library\Release\ReleaseNameHistoryReader;
use App\Library\Restore\RestoredSidecars;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\System\RereadReleaseFactsSystemTask;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\ControllerDatabaseTest;

/** A fact a rename carried outlives every later read of the name, and a misread one does not. */
final class CarriedReleaseFactsTest extends ControllerDatabaseTest
{
    private const string FIRST = '2026-08-31 00:00:00';
    private const string SECOND = '2026-09-25 10:00:00';
    private const string THIRD = '2026-10-25 10:00:00';
    private const string NOW = '2026-11-24 10:00:00';

    private const string RELEASE_NAME = 'Show.S01E04.1080p.DSNP.WEB-DL.PROPER.H264-LAZY.mkv';
    private const string CLEAN_NAME = 'Show (2022) - S01E04 - Reunion.mkv';
    private const string TAGGED_NAME = 'Show - S01E04 - [HDTV-1080p][x265] - Reunion.mkv';

    /** The loss: every fact of the release name went, because the clean name gives none. */
    public function testTheTaskKeepsWhatARenameCarried(): void
    {
        $this->renamedFile(self::RELEASE_NAME, self::CLEAN_NAME);

        $this->runTask();

        self::assertSame(['webdl', 1080, 'WEBDL-1080p', 'dsnp', 'LAZY', 1], $this->values(91));
        self::assertSame(ReleaseFactsParser::VERSION, $this->row(91)['parser_version']);
        self::assertSame(self::CLEAN_NAME, $this->row(91)['parsed_from']);
    }

    public function testTheTaskEmptiesAnEpisodeTitleAnOlderParserReadAsTheGroup(): void
    {
        $this->file(90, self::TAGGED_NAME, self::FIRST);
        $this->facts(90, ['source' => 'hdtv', 'resolution' => 1080, 'quality_name' => 'HDTV-1080p', 'release_group' => 'Reunion']);

        $this->runTask();

        self::assertSame(['hdtv', 1080, 'HDTV-1080p', null, null, 0], $this->values(90));
        self::assertSame(ReleaseFactsParser::VERSION, $this->row(90)['parser_version']);
    }

    /** Both in one row: the carried service stays and the misread group goes. */
    public function testTheTaskTellsACarriedFactFromAMisreadOneInOneRow(): void
    {
        $this->file(90, 'Show.S01E04.1080p.DSNP.HDTV.mkv', self::FIRST, self::SECOND);
        $this->file(91, self::TAGGED_NAME, self::SECOND);
        $this->facts(91, ['source' => 'hdtv', 'resolution' => 1080, 'quality_name' => 'HDTV-1080p', 'streaming_service' => 'dsnp', 'release_group' => 'Reunion']);

        $this->runTask();

        self::assertSame(['hdtv', 1080, 'HDTV-1080p', 'dsnp', null, 0], $this->values(91));
    }

    /** The group reads as an episode title from the present name, and an earlier name gives it. */
    public function testAGroupAnEarlierNameGivesIsNoEpisodeTitle(): void
    {
        $this->file(90, 'Show.S01E04.1080p.HDTV.x265-LAZY.mkv', self::FIRST, self::SECOND);
        $this->file(91, 'Show - S01E04 - [HDTV-1080p][x265] - LAZY.mkv', self::SECOND);
        $this->facts(91, ['source' => 'hdtv', 'resolution' => 1080, 'quality_name' => 'HDTV-1080p', 'release_group' => 'LAZY']);

        $this->runTask();

        self::assertSame('LAZY', $this->row(91)['release_group']);
    }

    /** The earlier row was purged, so the group could have come from its name. */
    public function testAGroupStaysWhereAnEarlierNameIsUnknown(): void
    {
        $this->file(91, self::TAGGED_NAME, self::SECOND);
        $this->facts(91, ['source' => 'hdtv', 'resolution' => 1080, 'quality_name' => 'HDTV-1080p', 'release_group' => 'Reunion']);

        $this->runTask();

        self::assertSame('Reunion', $this->row(91)['release_group']);
        self::assertSame(ReleaseFactsParser::VERSION, $this->row(91)['parser_version']);
    }

    /** A misread title a rename then carried is as wrong as before it. */
    public function testAMisreadTitleARenameCarriedGoes(): void
    {
        $this->renamedFile(self::TAGGED_NAME, self::CLEAN_NAME, ['source' => 'hdtv', 'resolution' => 1080, 'quality_name' => 'HDTV-1080p', 'release_group' => 'Reunion']);

        $this->runTask();

        self::assertSame(['hdtv', 1080, 'HDTV-1080p', null, null, 0], $this->values(91));
    }

    public function testAHyphenatedGroupIsCorrectedInItsOwnNameAndAfterARename(): void
    {
        $name = 'Show - S01E04 - [Bluray-1080p] - Crisis in Port -Team-subs.mkv';
        $this->file(80, $name, self::FIRST);
        $this->facts(80, ['source' => 'bluray', 'resolution' => 1080, 'quality_name' => 'Bluray-1080p', 'release_group' => 'subs']);
        $this->renamedFile($name, self::CLEAN_NAME, ['source' => 'bluray', 'resolution' => 1080, 'quality_name' => 'Bluray-1080p', 'release_group' => 'subs']);

        $this->runTask();

        self::assertSame('Team-subs', $this->row(80)['release_group']);
        self::assertSame(['bluray', 1080, 'Bluray-1080p', null, 'Team-subs', 0], $this->values(91));
    }

    /** The name gives 480 for a DVD, and a rename carried 1080 from a name that said so. */
    public function testACarriedResolutionIsNotReplacedByOneTheSourceImplies(): void
    {
        $this->file(90, 'Film.1080p.mkv', self::FIRST, self::SECOND);
        $this->file(91, 'Film [DVD].mkv', self::SECOND);
        $this->facts(91, ['source' => 'dvd', 'resolution' => 1080, 'quality_name' => 'DVD']);

        $this->runTask();

        self::assertSame(1080, $this->row(91)['resolution']);
    }

    public function testTheTaskFillsWhatTheOlderParserMissed(): void
    {
        $this->file(90, 'Film [WEB-DL] 4K-LAZY.mkv', self::FIRST);
        $this->facts(90, ['source' => 'webdl', 'quality_name' => 'WEBDL', 'release_group' => 'LAZY']);

        $this->runTask();

        self::assertSame(['webdl', 2160, 'WEBDL-2160p', null, 'LAZY', 0], $this->values(90));
    }

    /** A group the present parser refuses for a codec beside it, which no older version misread. */
    public function testAValueNoOlderParserIsKnownToHaveGotWrongStays(): void
    {
        $this->file(90, 'Film [DVD] -DTS-THC.mkv', self::FIRST);
        $this->facts(90, ['source' => 'dvd', 'resolution' => 480, 'quality_name' => 'DVD', 'release_group' => 'THC']);

        $this->runTask();

        self::assertSame('THC', $this->row(90)['release_group']);
    }

    public function testTheTaskFillsAFileWithNoRowFromItsName(): void
    {
        $this->file(90, self::RELEASE_NAME, self::FIRST);

        $this->runTask();

        self::assertSame(['webdl', 1080, 'WEBDL-1080p', 'dsnp', 'LAZY', 1], $this->values(90));
    }

    public function testTheTaskNeverTouchesAnEditedRow(): void
    {
        $this->file(90, self::TAGGED_NAME, self::FIRST);
        $this->facts(90, ['release_group' => 'Reunion', 'edited_at' => self::FIRST, 'notes' => 'Mine']);
        $before = $this->row(90);

        $this->runTask();

        self::assertSame($before, $this->row(90));
    }

    /** A note or an override in a row with no edit stamp is kept as well. */
    public function testTheTaskKeepsNotesAndOverrides(): void
    {
        $this->file(90, self::TAGGED_NAME, self::FIRST);
        $this->facts(90, ['release_group' => 'Reunion', 'notes' => 'Mine', 'revision_real' => 2, 'overrides_json' => '["release_group","source"]']);

        $this->runTask();

        $row = $this->row(90);
        self::assertSame([null, 1080, 'Reunion', 'Mine', 2, '["release_group","source"]'], [$row['source'], $row['resolution'], $row['release_group'], $row['notes'], $row['revision_real'], $row['overrides_json']]);
    }

    /** The stamp says which parser read the facts, so the task reads a carried row again. */
    public function testARenameKeepsTheParserVersionOfTheFactsItCarries(): void
    {
        $this->file(90, self::TAGGED_NAME, self::FIRST, self::SECOND);
        $this->file(91, self::CLEAN_NAME, self::SECOND);
        $this->facts(90, ['release_group' => 'Reunion']);

        self::assertTrue($this->service(MediaFileReleaseRepository::class)->carryOverAndMerge(90, 91, self::TAGGED_NAME, self::CLEAN_NAME, self::SECOND)->isSuccess());
        self::assertSame(1, $this->row(91)['parser_version']);
        $this->runTask();

        self::assertSame([null, ReleaseFactsParser::VERSION], [$this->row(91)['release_group'], $this->row(91)['parser_version']]);
    }

    public function testARestoreCarriesBackWhatTheDisplacedFileHolds(): void
    {
        $this->file(90, self::CLEAN_NAME, self::FIRST, self::SECOND, DeleteReason::PROCESSED);
        $this->file(91, 'Show (2022) - S01E04 - Reunion [CMv1].mkv', self::SECOND);
        $releases = $this->service(MediaFileReleaseRepository::class);
        $edited = (new ReleaseFactsParser())->parse(self::RELEASE_NAME)->withChanged(['release_group' => 'MINE', 'notes' => 'Mine']);
        self::assertTrue($releases->saveEdited([['media_file_id' => 91, 'facts' => $edited, 'parsed_from' => 'x']], self::SECOND)->isSuccess());

        $restored = $this->service(MediaFileLifecycleRepository::class)->restoreTrashedVersion(90, self::NOW, 91, '/trash/x.mkv');

        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame(['webdl', 1080, 'WEBDL-1080p', 'dsnp', 'MINE', 1], $this->values(90));
        self::assertSame(['Mine', self::SECOND], [$this->row(90)['notes'], $this->row(90)['edited_at']]);
    }

    public function testARestoreThatDisplacesNothingFillsTheFileFromEveryNameItHad(): void
    {
        $this->file(90, self::RELEASE_NAME, self::FIRST, self::SECOND);
        $this->file(91, self::CLEAN_NAME, self::SECOND, self::THIRD, DeleteReason::TRASHED);

        self::assertTrue($this->service(MediaFileLifecycleRepository::class)->restoreTrashedVersion(91, self::NOW)->isSuccess());

        self::assertSame(['webdl', 1080, 'WEBDL-1080p', 'dsnp', 'LAZY', 1], $this->values(91));
    }

    public function testAScanThatRevivesAFileFillsItFromEveryNameItHad(): void
    {
        $this->file(90, self::RELEASE_NAME, self::FIRST, self::SECOND);
        $this->file(91, self::CLEAN_NAME, self::SECOND, self::THIRD, DeleteReason::MISSING);

        self::assertSame(91, $this->service(MediaFileLifecycleRepository::class)->tryRestoreDeletedFile($this->path(self::CLEAN_NAME), 4096, 1700000000, 'hash')->getValue());

        self::assertSame(['webdl', 1080, 'WEBDL-1080p', 'dsnp', 'LAZY', 1], $this->values(91));
    }

    /** A later name wins over an earlier one, as the renames themselves had it. */
    public function testTheNamesOfARevivedFileMergeInTheirOrder(): void
    {
        $this->file(89, 'Show.S01E04.720p.DSNP.WEBRip-OLD.mkv', self::FIRST, self::SECOND);
        $this->file(90, 'Show.S01E04.1080p.BluRay-NEW.mkv', self::SECOND, self::THIRD);
        $this->file(91, self::CLEAN_NAME, self::THIRD, self::NOW, DeleteReason::TRASHED);

        self::assertTrue($this->service(MediaFileLifecycleRepository::class)->restoreTrashedVersion(91, self::NOW)->isSuccess());

        self::assertSame(['bluray', 1080, 'Bluray-1080p', 'dsnp', 'NEW', 0], $this->values(91));
    }

    public function testASidecarARestoreRenamesBackKeepsItsFacts(): void
    {
        $sidecar = 'Show (2022) - S01E04 - Reunion.en.srt';
        $this->file(90, $sidecar, self::FIRST, self::SECOND);
        $this->file(91, 'Show (2022) - S01E04 - Reunion [CMv1].en.srt', self::SECOND);
        $this->facts(91, ['release_group' => 'LAZY', 'edited_at' => self::SECOND]);
        file_put_contents($this->path('Show (2022) - S01E04 - Reunion [CMv1].en.srt'), 'subtitle');

        $ids = $this->service(RestoredSidecars::class)->renameBack($this->path('Show (2022) - S01E04 - Reunion [CMv1].mkv'), $this->path(self::CLEAN_NAME));

        self::assertCount(1, $ids);
        self::assertSame(['LAZY', self::SECOND], [$this->row($ids[0])['release_group'], $this->row($ids[0])['edited_at']]);
        self::assertSame('LAZY', $this->row(91)['release_group'], 'The edited row of the renamed file stays too.');
    }

    /**
     * A sidecar whose row the database did not answer about keeps the name the replacement gave
     * it, because renaming it back would leave its row naming a file that is no longer there.
     */
    public function testASidecarWhoseRowReadFailsKeepsItsName(): void
    {
        $this->file(90, 'Show (2022) - S01E04 - Reunion.en.srt', self::FIRST, self::SECOND);
        $this->file(91, 'Show (2022) - S01E04 - Reunion [CMv1].en.srt', self::SECOND);
        file_put_contents($this->path('Show (2022) - S01E04 - Reunion [CMv1].en.srt'), 'subtitle');
        // Only the read of a live file by its path touches the entries of an item, so a row of
        // them that cannot be read fails that read alone.
        self::assertTrue($this->db->exec('ALTER TABLE media_entry_items RENAME TO answering_entry_items'));
        self::assertTrue($this->db->exec('CREATE VIEW media_entry_items AS SELECT abs(-9223372036854775808) AS media_item_id, 0 AS media_entry_id, 1 AS position'));

        $ids = $this->service(RestoredSidecars::class)->renameBack($this->path('Show (2022) - S01E04 - Reunion [CMv1].mkv'), $this->path(self::CLEAN_NAME));

        self::assertSame(
            [[], true, false, 1],
            [$ids, is_file($this->path('Show (2022) - S01E04 - Reunion [CMv1].en.srt')), is_file($this->path('Show (2022) - S01E04 - Reunion.en.srt')), $this->db->querySingle('SELECT deleted_at IS NULL FROM media_files WHERE id = 91')],
        );
    }

    /** Version 3 read no group from such a name, and the rows of a production install hold none. */
    public function testTheTaskFillsAGroupAfterACodec(): void
    {
        $this->file(90, 'Film [DVD][x265] -x265-THC.mkv', self::FIRST);
        $this->facts(90, ['source' => 'dvd', 'resolution' => 480, 'quality_name' => 'DVD', 'parser_version' => 3]);
        $this->file(91, 'Film [DVD][x265] -x265-THC (2).mkv', self::FIRST);
        $this->facts(91, ['source' => 'dvd', 'resolution' => 480, 'quality_name' => 'DVD', 'release_group' => 'MINE', 'parser_version' => 3, 'edited_at' => self::FIRST]);

        $this->runTask();

        self::assertSame(['THC', ReleaseFactsParser::VERSION], [$this->row(90)['release_group'], $this->row(90)['parser_version']]);
        self::assertSame(['MINE', 3], [$this->row(91)['release_group'], $this->row(91)['parser_version']], 'An edited row is left alone.');
    }

    /** The row of a file a task replaced keeps its edits, and the newer ones of its successor win. */
    public function testARestoreTakesTheNewerEditsOfTheFileItDisplaces(): void
    {
        $this->file(90, self::CLEAN_NAME, self::FIRST, self::SECOND, DeleteReason::PROCESSED);
        $this->file(91, 'Show (2022) - S01E04 - Reunion [CMv1].mkv', self::SECOND);
        $this->facts(90, ['release_group' => 'OLD', 'edited_at' => self::FIRST]);
        $this->facts(91, ['release_group' => 'NEW', 'edited_at' => self::SECOND]);

        self::assertTrue($this->service(MediaFileLifecycleRepository::class)->restoreTrashedVersion(90, self::NOW, 91, '/trash/x.mkv')->isSuccess());

        self::assertSame(['NEW', self::SECOND], [$this->row(90)['release_group'], $this->row(90)['edited_at']]);
    }

    /** A carry that failed left the successor with what its name gives, and the edits with the original. */
    public function testARestoreKeepsTheEditsACarryNeverTookToTheFileItDisplaces(): void
    {
        $this->file(90, self::CLEAN_NAME, self::FIRST, self::SECOND, DeleteReason::PROCESSED);
        $this->file(91, 'Show (2022) - S01E04 - Reunion [CMv1].mkv', self::SECOND);
        $this->facts(90, ['release_group' => 'MINE', 'edited_at' => self::FIRST]);
        $this->facts(91, []);

        self::assertTrue($this->service(MediaFileLifecycleRepository::class)->restoreTrashedVersion(90, self::NOW, 91, '/trash/x.mkv')->isSuccess());

        self::assertSame(['MINE', self::FIRST], [$this->row(90)['release_group'], $this->row(90)['edited_at']]);
    }

    /** @return iterable<string, array{string, string}> a deleted reason, and what brings the file back */
    public static function removals(): iterable
    {
        yield 'a missing file a scan finds again' => [DeleteReason::MISSING, 'scan'];
        yield 'a removed library path added back' => [DeleteReason::LIBRARY_PATH_DELETED, 'scan'];
        yield 'a trashed file restored' => [DeleteReason::TRASHED, 'restore'];
        yield 'a replaced file whose successor is gone' => [DeleteReason::PROCESSED, 'restore'];
    }

    /** Every cleanup leaves an edited row, and the file that returns has its edits. */
    #[DataProvider('removals')]
    public function testAFileThatReturnsHasItsEdits(string $reason, string $return): void
    {
        $this->file(90, self::CLEAN_NAME, self::FIRST, self::SECOND, $reason);
        $this->facts(90, ['release_group' => 'MINE', 'notes' => 'Mine', 'overrides_json' => '["release_group"]', 'edited_at' => self::FIRST]);
        $cleaner = $this->service(RegenerableFileDataCleaner::class);
        self::assertTrue($cleaner->purgeByMediaFileIds([90])->isSuccess());
        self::assertTrue($cleaner->purgeByScope([$this->libraryPath], [])->isSuccess());

        $lifecycle = $this->service(MediaFileLifecycleRepository::class);
        if ($return === 'scan') {
            self::assertSame(90, $lifecycle->tryRestoreDeletedFile($this->path(self::CLEAN_NAME), 4096, 1700000000, 'hash')->getValue());
        } else {
            self::assertTrue($lifecycle->restoreTrashedVersion(90, self::NOW)->isSuccess());
        }

        $row = $this->row(90);
        self::assertSame(['MINE', 'Mine', '["release_group"]', self::FIRST], [$row['release_group'], $row['notes'], $row['overrides_json'], $row['edited_at']]);
    }

    /** A row with an override and no stamp is a person's choice too, and a plain one goes. */
    public function testAScopeCleanupTakesOnlyUneditedRows(): void
    {
        foreach ([90 => [], 91 => ['edited_at' => self::FIRST], 92 => ['overrides_json' => '["source"]'], 93 => ['overrides_json' => '']] as $id => $facts) {
            $this->file($id, 'file' . $id . '.mkv', self::FIRST, self::SECOND, DeleteReason::MISSING);
            $this->facts($id, $facts);
        }

        self::assertTrue($this->service(RegenerableFileDataCleaner::class)->purgeByScope([$this->libraryPath], [])->isSuccess());

        self::assertSame([91, 92], $this->releaseIds());
    }

    /** @return iterable<string, array{string, bool, bool}> a deleted reason, whether an event names a successor, and whether the row stays */
    public static function replacedRows(): iterable
    {
        yield 'renamed' => [DeleteReason::RENAMED, false, true];
        yield 'moved' => [DeleteReason::MOVED, false, true];
        yield 'changed in place' => [DeleteReason::CHANGED, false, true];
        yield 'rolled back' => [DeleteReason::ROLLED_BACK, false, true];
        yield 'replaced by a task' => [DeleteReason::PROCESSED, true, true];
        yield 'written over by a task' => [DeleteReason::PROCESSED, false, false];
        yield 'missing' => [DeleteReason::MISSING, false, false];
        yield 'trashed' => [DeleteReason::TRASHED, false, false];
        yield 'upgraded' => [DeleteReason::MEDIA_MANAGER_UPGRADED, true, false];
    }

    /** A carry that worked took the row with it, so one a replaced file still has holds facts nothing else does. */
    #[DataProvider('replacedRows')]
    public function testAScopeCleanupKeepsTheFactsOfAFailedCarry(string $reason, bool $event, bool $stays): void
    {
        $this->file(90, self::RELEASE_NAME, self::FIRST, self::SECOND, $reason);
        $this->file(91, self::CLEAN_NAME, self::SECOND);
        $this->facts(90, ['release_group' => 'LAZY']);
        if ($event) {
            $this->event(90, 91);
        }

        self::assertTrue($this->service(RegenerableFileDataCleaner::class)->purgeByScope([$this->libraryPath], [])->isSuccess());

        self::assertSame($stays ? [90] : [], $this->releaseIds());
    }

    public function testASidecarWhoseCarryFailsKeepsItsFacts(): void
    {
        $sidecar = 'Show (2022) - S01E04 - Reunion.en.srt';
        $this->file(90, $sidecar, self::FIRST, self::SECOND);
        $this->file(91, 'Show (2022) - S01E04 - Reunion [CMv1].en.srt', self::SECOND);
        $this->facts(91, ['release_group' => 'LAZY']);
        file_put_contents($this->path('Show (2022) - S01E04 - Reunion [CMv1].en.srt'), 'subtitle');
        $this->db->exec("CREATE TRIGGER refuse_carry BEFORE INSERT ON media_file_releases WHEN NEW.media_file_id > 91 BEGIN SELECT RAISE(ABORT, 'carry refused'); END");

        self::assertCount(1, $this->service(RestoredSidecars::class)->renameBack($this->path('Show (2022) - S01E04 - Reunion [CMv1].mkv'), $this->path(self::CLEAN_NAME)));

        self::assertSame([91], $this->releaseIds());
        self::assertTrue($this->service(RegenerableFileDataCleaner::class)->purgeByScope([$this->libraryPath], [])->isSuccess());
        self::assertSame([91], $this->releaseIds(), 'The next scan leaves them too.');
    }

    /** Purge Scanned Data deletes the files' own rows, and a release row left behind would refuse that. */
    public function testAConfirmedPurgeTakesTheEditsToo(): void
    {
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        $this->file(90, self::CLEAN_NAME, self::FIRST);
        $this->file(91, 'gone.mkv', self::FIRST, self::SECOND, DeleteReason::MISSING);
        $this->facts(90, ['release_group' => 'MINE', 'edited_at' => self::FIRST]);
        $this->facts(91, ['release_group' => 'MINE', 'edited_at' => self::FIRST]);

        $purged = $this->service(LibraryDataPurger::class)->purgeByPath($this->libraryPath);

        self::assertTrue($purged->isSuccess(), $purged->getMessage());
        self::assertSame([], $this->releaseIds());
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM media_files WHERE id IN (90, 91)'));
    }

    /** @return list<int> the files of 90 and up that have a release row */
    private function releaseIds(): array
    {
        $ids = [];
        $rows = $this->db->query('SELECT media_file_id FROM media_file_releases WHERE media_file_id >= 90 ORDER BY media_file_id');
        self::assertNotFalse($rows);
        while (($row = $rows->fetchArray(SQLITE3_NUM)) !== false) {
            $ids[] = Cast::toInt($row[0]);
        }

        return $ids;
    }

    public function testTheHistoryFollowsEventsBytesAndPathsToTheFirstName(): void
    {
        $this->file(86, 'one.avi', self::FIRST, self::SECOND, DeleteReason::PROCESSED);
        $this->file(87, 'two.mkv', self::SECOND, self::THIRD, DeleteReason::CHANGED);
        $this->file(88, 'two.mkv', self::THIRD, '2026-11-01 10:00:00', DeleteReason::MOVED);
        $this->file(89, 'three.mkv', '2026-11-01 10:00:00');
        $this->db->exec("UPDATE media_files SET edge_hash = CAST('first' AS BLOB) WHERE id = 86");
        $this->db->exec("UPDATE media_files SET edge_hash = CAST('changed' AS BLOB) WHERE id = 87");
        $this->event(86, 87);

        $history = $this->history(89, 'three.mkv');

        self::assertSame(['three.mkv', 'two.mkv', 'two.mkv', 'one.avi'], $history->names);
        self::assertTrue($history->complete);
    }

    /** A row of another file that went at the same second is no earlier name. */
    public function testTheHistoryTakesNoUnrelatedRow(): void
    {
        $this->file(80, 'split-source.mkv', self::FIRST, self::SECOND, DeleteReason::CONSUMED);
        $this->file(81, 'other-bytes.mkv', self::FIRST, self::SECOND);
        $this->file(82, 'gone.mkv', self::FIRST, self::SECOND, DeleteReason::MISSING);
        $this->file(83, 'empty.mkv', self::FIRST, self::SECOND);
        $this->file(84, 'kept.mkv', self::FIRST);
        $this->file(90, 'present.mkv', self::SECOND);
        $this->db->exec("UPDATE media_files SET edge_hash = CAST('other' AS BLOB) WHERE id = 81");
        $this->db->exec('UPDATE media_files SET file_size = 0 WHERE id = 83');
        $this->event(80, 90);
        $this->event(84, 90);

        $history = $this->history(90, 'present.mkv');

        self::assertSame(['present.mkv'], $history->names);
        self::assertFalse($history->complete, 'The item is older than the file, so a name may be unknown.');
    }

    /** Two rows with the same bytes went at once, and either could be the file. */
    public function testTheHistoryEndsWhereTwoFilesCouldBeTheEarlierOne(): void
    {
        $this->file(80, 'a.mkv', self::FIRST, self::SECOND);
        $this->file(81, 'b.mkv', self::FIRST, self::SECOND);
        $this->file(90, 'present.mkv', self::SECOND);

        $history = $this->history(90, 'present.mkv');

        self::assertSame(['present.mkv'], $history->names);
        self::assertFalse($history->complete);
    }

    public function testAFileWithNoRowHasItsOwnNameAlone(): void
    {
        $history = $this->history(4040, 'unknown.mkv');

        self::assertSame(['unknown.mkv'], $history->names);
        self::assertFalse($history->complete);
    }

    /**
     * A file a rename moved from row 90 to row 91, whose facts an older parser read.
     *
     * @param array<string, mixed>|null $facts
     */
    private function renamedFile(string $oldName, string $newName, ?array $facts = null): void
    {
        $this->file(90, $oldName, self::FIRST, self::SECOND);
        $this->file(91, $newName, self::SECOND);
        $read = (new ReleaseFactsParser())->parse($oldName);
        $this->facts(90, $facts ?? [
            'source' => $read->source, 'resolution' => $read->resolution, 'quality_name' => $read->qualityName,
            'streaming_service' => $read->streamingService, 'release_group' => $read->releaseGroup, 'proper' => (int) $read->proper,
        ]);
        $releases = $this->service(MediaFileReleaseRepository::class);
        self::assertTrue($releases->carryOverAndMerge(90, 91, $oldName, $newName, self::SECOND)->isSuccess());
        self::assertTrue($releases->deleteByMediaFileIds([90])->isSuccess());
        $this->db->exec('UPDATE media_file_releases SET parser_version = 1');
    }

    private function file(int $id, string $name, string $createdAt, ?string $deletedAt = null, string $reason = DeleteReason::RENAMED): void
    {
        $this->seedFile($id, 1, $this->path($name));
        $stmt = $this->db->prepare("UPDATE media_files SET library_id = 1, file_size = 4096, file_mtime = 1700000000, edge_hash = CAST('hash' AS BLOB),
            created_at = :created, deleted_at = :deleted, deleted_reason = :reason WHERE id = :id");
        self::assertNotFalse($stmt);
        $stmt->bindValue(':created', $createdAt, SQLITE3_TEXT);
        $stmt->bindValue(':deleted', $deletedAt, $deletedAt === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':reason', $deletedAt === null ? null : $reason, $deletedAt === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        self::assertNotFalse($stmt->execute());
    }

    /** @param array<string, mixed> $facts */
    private function facts(int $id, array $facts): void
    {
        $this->insert('media_file_releases', $facts + [
            'media_file_id' => $id, 'parsed_from' => 'x', 'parser_version' => 1, 'created_at' => self::FIRST, 'updated_at' => self::FIRST,
        ]);
    }

    private function event(int $from, int $to): void
    {
        $this->insert('media_file_events', ['media_file_id' => $from, 'new_media_file_id' => $to, 'kind' => 'evaluated']);
    }

    private function path(string $name): string
    {
        return $this->libraryPath . '/Example/' . $name;
    }

    private function history(int $id, string $name): ReleaseNameHistory
    {
        $history = $this->service(ReleaseNameHistoryReader::class)->forFile($id, $name);
        self::assertTrue($history->isSuccess(), $history->getMessage());

        return $history->getValue();
    }

    private function runTask(): void
    {
        $ran = $this->service(RereadReleaseFactsSystemTask::class)->execute(
            new TaskExecutionContext(1, TaskKeys::of(RereadReleaseFactsSystemTask::class), [], [], null),
            self::createStub(TaskProgressReporter::class),
        );
        self::assertTrue($ran->isSuccess(), $ran->getMessage());
    }

    /** @return list<mixed> */
    private function values(int $id): array
    {
        $row = $this->row($id);

        return [$row['source'], $row['resolution'], $row['quality_name'], $row['streaming_service'], $row['release_group'], Cast::toInt($row['proper'])];
    }

    /** @return array<string, mixed> */
    private function row(int $id): array
    {
        $row = $this->db->querySingle('SELECT * FROM media_file_releases WHERE media_file_id = ' . $id, true);
        self::assertIsArray($row);
        self::assertNotSame([], $row, 'File ' . $id . ' has no release facts.');

        /** @var array<string, mixed> $row */
        return $row;
    }
}
