<?php

declare(strict_types=1);

namespace Tests\Integration\MediaProcessing\Subtitles\Checks;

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
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SubtitleLanguageFromName;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Files\DeleteReason;
use App\Library\Scanner\EdgeHashProcessor;
use App\MediaProcessing\Subtitles\Checks\ExistingSubtitlesListed;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleCounts;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleFilter;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleListing;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleOrigin;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReason;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSelection;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSelectionCounts;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleStatus;
use App\MediaProcessing\Subtitles\Checks\SubtitleArrival;
use App\MediaProcessing\Subtitles\Checks\SubtitleArrivalKind;
use App\MediaProcessing\Subtitles\Checks\SubtitleCheckKind;
use App\MediaProcessing\Subtitles\Checks\SubtitleCheckRepository;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\MediaProcessing\Subtitles\Checks\SubtitleContentHash;
use App\MediaProcessing\Subtitles\Checks\SubtitleRewrite;
use App\MediaProcessing\Subtitles\Checks\VideoRewrite;
use App\MediaProcessing\Subtitles\Inventory\VobSubLanguages;
use App\Tasks\SubtitleChecks\TaskSubtitleTiming;
use App\Tasks\User\Subtitles\SyncSubtitleFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Each rule of the subtitle checks, run through {@see SubtitleChecks} on a migrated database and
 * real files: a check belongs to the subtitle's whole content and the video it was checked on, a
 * rename or a move of either keeps it, a task that keeps the timing carries it, and a video or
 * subtitle replaced from outside puts the subtitle back on the list.
 */
final class SubtitleChecksTest extends TestCase
{
    use \Tests\Support\AssertsResults;
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-11-28 10:00:00';

    private string $tempDir = '';
    private ?MainDatabase $mainDatabase = null;
    private int $itemId = 0;
    private int $libraryId = 0;
    private bool $listing = true;
    private string $languages = 'en';
    private bool $noLanguage = true;
    private bool $embedded = true;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('subtitle-checks');
        $this->runMigration();
        $this->itemId = $this->item();
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    public function testWhileListingIsOffNoNewSubtitleIsListed(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $subtitle = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));
        $this->listing = false;

        self::assertSame(SubtitleArrivalKind::Ignored, $this->arrive($subtitle)->kind);
        self::assertSame([], $this->rows());
    }

    public function testListingALibraryAddsItsExistingSubtitlesOnce(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $english = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));
        $french = $this->subtitle('Show - S01E01.fr.srt', self::cues('Bonjour'));
        $this->file('Song.lrc', '[00:01.00]A line of a song');
        $this->listing = false;
        $this->languages = 'en,fr';

        self::assertSame(2, $this->listLibrary()->listed(), 'A person asked, so the switch does not matter, and lyrics are no subtitles.');
        self::assertSame(0, $this->listLibrary()->listed());
        self::assertSame([[$english, null, 'library', 'new', null], [$french, null, 'library', 'new', null]], $this->rows());
    }

    /**
     * A file whose row has no edge hash yet has no edge key, so its row keeps the hash of its
     * content, and two such files never share one key, by which the page finds each row's facts.
     */
    public function testListingALibraryGivesAFileWithNoEdgeHashItsContentHash(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));
        $this->subtitle('Show - S01E01.en.sdh.srt', self::cues('Hello [door]'));
        self::assertTrue($this->db()->exec('UPDATE media_files SET edge_hash = NULL'));

        self::assertSame(2, $this->listLibrary()->listed());

        $keys = [];
        $result = $this->db()->query('SELECT subtitle_hash FROM media_new_subtitles ORDER BY id');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $keys[] = RowCast::string($row['subtitle_hash'] ?? null);
        }
        self::assertSame([SubtitleContentHash::ofBytes(self::cues('Hello')), SubtitleContentHash::ofBytes(self::cues('Hello [door]'))], $keys);
    }

    public function testAListedSubtitleKeepsItsRowWhenRenamedAndIsCheckedByItsContent(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        $subtitle = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));
        $this->listLibrary();

        $renamed = $this->renameFile($subtitle, 'Show - S01E01.English.srt', DeleteReason::MOVED);
        $arrival = $this->arrive($renamed);

        self::assertSame(SubtitleArrivalKind::Waiting, $arrival->kind, 'The rename keeps the row, which still waits.');
        self::assertSame([[$renamed, null, 'library', 'new', null]], $this->rows());
        $this->markRow($arrival);
        self::assertSame(
            [[SubtitleContentHash::ofBytes(self::cues('Hello')), $this->edgeHashOf($video), strlen('video one'), 'marked']],
            $this->checksStored(),
        );
    }

    /** The page holds a file when a row names it, or names a subtitle of the same media item, checked or not. */
    public function testThePageHoldsTheFilesOfTheItemsItLists(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        $subtitle = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));
        $ask = fn(int ...$files): mixed => $this->checks()->holdsAnyOf(array_values($files))->getValue();
        self::assertFalse($ask($video, $subtitle), 'The page holds nothing yet.');

        $arrival = $this->arrive($subtitle);
        $this->itemId = $this->itemOfAnotherTitle();
        $other = $this->video('Other.mkv', 'video two');

        self::assertTrue($ask($subtitle));
        self::assertTrue($ask($other, $video), 'The video of a listed subtitle changes what its row shows.');
        self::assertFalse($ask($other));
        $this->markRow($arrival);
        self::assertTrue($ask($video), 'A checked row can wait again.');
        self::assertFalse($ask());
    }

    public function testANewSubtitleWaitsForACheck(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $subtitle = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));

        $arrival = $this->arrive($subtitle);

        self::assertSame(SubtitleArrivalKind::Waiting, $arrival->kind);
        self::assertTrue($arrival->waits());
        self::assertSame(1, $this->waiting());
        self::assertSame([[$subtitle, null, 'scan', 'new', null]], $this->rows());
    }

    /** A download reported twice changes its row once, so only the first report raises the toast. */
    public function testAWaitingSubtitleReportedAgainChangesNothing(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $subtitle = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));
        $first = $this->arrive($subtitle, NewSubtitleSource::Bazarr);
        $listedAt = $this->db()->querySingle('SELECT listed_at FROM media_new_subtitles');

        $second = $this->arrive($subtitle, NewSubtitleSource::Bazarr);

        self::assertTrue($first->raisesToast());
        self::assertSame([SubtitleArrivalKind::Waiting, $first->newSubtitleId, false], [$second->kind, $second->newSubtitleId, $second->changed]);
        self::assertFalse($second->raisesToast());
        self::assertSame($listedAt, $this->db()->querySingle('SELECT listed_at FROM media_new_subtitles'));
        self::assertSame([[$subtitle, null, 'bazarr', 'new', null]], $this->rows());
    }

    /**
     * A VobSub subtitle is an index and a file of pictures. The page lists the pair once, by its
     * index, whichever file reaches Tabularr first, and a `.sub` with no index beside it is a
     * MicroDVD text subtitle, which is listed by itself.
     */
    public function testAVobSubPairIsListedOnceByItsIndex(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $pictures = $this->subtitle('Show - S01E01.en.sub', 'pictures');
        $index = $this->subtitle('Show - S01E01.en.idx', 'index');
        $microDvd = $this->subtitle('Show - S01E02.en.sub', '{1}{25}Hello');

        $fromPictures = $this->arrive($pictures);
        $fromIndex = $this->arrive($index);
        $this->arrive($microDvd);

        self::assertSame([SubtitleArrivalKind::Waiting, SubtitleArrivalKind::Waiting], [$fromPictures->kind, $fromIndex->kind]);
        self::assertSame($fromPictures->newSubtitleId, $fromIndex->newSubtitleId, 'Both files reach the one row of the pair.');
        self::assertFalse($fromIndex->changed);
        self::assertSame([[$index, null, 'scan', 'new', null], [$microDvd, null, 'scan', 'new', null]], $this->rows());
    }

    /** The check of an index covers its pictures, so new pictures under the same index put the pair back on the list. */
    public function testNewPicturesPutACheckedIndexBackOnTheList(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $pictures = $this->subtitle('Show - S01E01.en.sub', 'pictures');
        $index = $this->subtitle('Show - S01E01.en.idx', 'index');
        $this->markRow($this->arrive($index));

        $this->arrive($this->replaceAtPath($pictures, 'other pictures from Bazarr'), NewSubtitleSource::Bazarr);

        self::assertSame([[$index, null, 'bazarr', 'subtitle_replaced', null]], $this->rows());
    }

    /** A pair whose index Tabularr does not hold yet waits for the index, which is listed when it arrives. */
    public function testPicturesWhoseIndexIsNotHeldYetAreNotListed(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $pictures = $this->subtitle('Show - S01E01.en.sub', 'pictures');
        file_put_contents($this->tempDir . '/Show - S01E01.en.idx', 'index');

        self::assertSame(SubtitleArrivalKind::Ignored, $this->arrive($pictures)->kind);
        self::assertSame([], $this->rows());
    }

    public function testListingALibraryListsAPairByItsIndex(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $this->subtitle('Show - S01E01.en.sub', 'pictures');
        $index = $this->subtitle('Show - S01E01.en.idx', 'index');

        self::assertSame(1, $this->listLibrary()->listed());
        self::assertSame([[$index, null, 'library', 'new', null]], $this->rows());
    }

    public function testMarkingARowCheckedTakesItOffTheListAndKeepsThePair(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        $subtitle = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));
        $row = $this->arrive($subtitle)->newSubtitleId;
        self::assertNotNull($row);

        $marked = self::assertSucceeded($this->checks()->markChecked([$row], SubtitleCheckKind::Marked));

        self::assertSame(1, $marked);
        self::assertSame(0, $this->waiting());
        self::assertSame(
            [[SubtitleContentHash::ofBytes(self::cues('Hello')), $this->edgeHashOf($video), strlen('video one'), 'marked']],
            $this->checksStored(),
        );
    }

    public function testAMarkChecksTheContentOnDiskNow(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $subtitle = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));
        $arrival = $this->arrive($subtitle);
        self::assertNotFalse(file_put_contents($this->pathOf($subtitle), self::cues('Hello there')));

        $this->markRow($arrival);

        self::assertSame(SubtitleContentHash::ofBytes(self::cues('Hello there')), $this->checksStored()[0][0], 'A person looked at the file as it is now, before any scan saw the change.');
    }

    public function testARenamedSubtitleKeepsItsRowAndItsCheck(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $subtitle = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));
        $this->markRow($this->arrive($subtitle));

        $renamed = $this->renameFile($subtitle, 'Show - S01E01.English.srt', DeleteReason::RENAMED);
        $arrival = $this->arrive($renamed);

        self::assertSame(SubtitleArrivalKind::Followed, $arrival->kind);
        self::assertSame(0, $this->waiting());
        self::assertSame([$renamed], array_column($this->rows(), 0), 'The page keeps one row, which names the new file.');
    }

    public function testAnExistingSubtitleUnderANewNameStaysOffThePage(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $subtitle = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));

        $renamed = $this->renameFile($subtitle, 'Show - S01E01.English.srt', DeleteReason::MOVED);
        $arrival = $this->arrive($renamed);

        self::assertSame(SubtitleArrivalKind::Earlier, $arrival->kind);
        self::assertSame([], $this->rows());
    }

    public function testATimingChangeInsideALargeSubtitleIsNewContent(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $large = self::largeCues('00:10:00,000');
        $subtitle = $this->subtitle('Show - S01E01.en.srt', $large);
        $this->markRow($this->arrive($subtitle));

        $changed = self::largeCues('00:10:01,000');
        self::assertSame(strlen($large), strlen($changed));
        self::assertSame(substr($large, 0, 65536), substr($changed, 0, 65536), 'The first 64 KB are the same.');
        self::assertSame(substr($large, -65536), substr($changed, -65536), 'The last 64 KB are the same.');
        $replaced = $this->replaceAtPath($subtitle, $changed);
        $arrival = $this->arrive($replaced, NewSubtitleSource::Bazarr);

        self::assertSame(SubtitleArrivalKind::Waiting, $arrival->kind);
        self::assertSame([[$replaced, null, 'bazarr', 'subtitle_replaced', null]], $this->rows());
    }

    /**
     * The page says who wrote a waiting subtitle and when, so new content Bazarr writes over a
     * subtitle a scan listed names Bazarr with the time of its download, while the row keeps the
     * reason it waits for, because nobody has checked it since.
     */
    public function testNewContentOverAWaitingSubtitleTakesTheNewSourceWithItsTime(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $subtitle = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));
        $row = (int) $this->arrive($subtitle)->newSubtitleId;
        self::assertNotFalse($this->db()->exec("UPDATE media_new_subtitles SET listed_at = '2026-01-01 08:00:00'"));

        $replaced = $this->replaceAtPath($subtitle, self::cues('Hello, from Bazarr'));
        $arrival = $this->arrive($replaced, NewSubtitleSource::Bazarr);

        self::assertSame($row, $arrival->newSubtitleId);
        self::assertTrue($arrival->waits());
        self::assertSame([[$replaced, null, 'bazarr', 'new', null]], $this->rows());
        self::assertNotSame('2026-01-01 08:00:00', $this->db()->querySingle('SELECT listed_at FROM media_new_subtitles WHERE id = ' . $row));
    }

    public function testTheSameContentWrittenAgainKeepsItsCheck(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $subtitle = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));
        $this->markRow($this->arrive($subtitle));

        $arrival = $this->arrive($this->replaceAtPath($subtitle, self::cues('Hello')));

        self::assertSame(SubtitleArrivalKind::Followed, $arrival->kind);
        self::assertSame(0, $this->waiting());
    }

    public function testARenamedVideoKeepsEveryCheck(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        $this->markRow($this->arrive($this->subtitle('Show - S01E01.en.srt', self::cues('Hello'))));

        $renamed = $this->renameFile($video, 'Show - S01E01 - Pilot.mkv', DeleteReason::RENAMED);
        $reopened = self::assertSucceeded($this->checks()->videoArrived($renamed));

        self::assertSame(0, $reopened);
        self::assertSame(0, $this->waiting());
    }

    /**
     * A media item holds every version of a film, so a second version that arrives beside the
     * first changes nothing for the subtitle that is named after the first.
     */
    public function testASecondVersionOfTheVideoLeavesTheSubtitleOfTheFirstChecked(): void
    {
        $this->video('Film (2001) - 1080p.mkv', 'the film in 1080p');
        $this->markRow($this->arrive($this->subtitle('Film (2001) - 1080p.en.srt', self::cues('Hello'))));

        $second = $this->video('Film (2001) - 2160p.mkv', 'the film in 2160p, from another release');
        $reopened = self::assertSucceeded($this->checks()->videoArrived($second));

        self::assertSame(0, $reopened);
        self::assertSame(0, $this->waiting());
    }

    /** A task that cuts one version of a film carries the check of its subtitle, and has the subtitle of the other version alone. */
    public function testACutOfOneVersionCarriesTheCheckOfItsSubtitleAlone(): void
    {
        $this->video('Film (2001) - 1080p.mkv', 'the film in 1080p');
        $this->markRow($this->arrive($this->subtitle('Film (2001) - 1080p.en.srt', self::cues('Hello'))));
        $second = $this->video('Film (2001) - 2160p.mkv', 'the film in 2160p, from another release');
        $this->markRow($this->arrive($this->subtitle('Film (2001) - 2160p.en.srt', self::cues('Hello again'))));

        $cut = $this->replaceAtPath($second, 'the film in 2160p, cut');
        $carried = self::assertSucceeded($this->checks()->videoRewritten($second, $cut, VideoRewrite::Cut));

        self::assertSame(1, $carried);
        self::assertSame(['checked', 'checked'], [$this->rows()[0][4], $this->rows()[1][4]]);
        self::assertSame(['marked', 'marked', 'carried'], array_column($this->checksStored(), 3), 'Only the subtitle of the cut version has a check on the new video.');
    }

    /**
     * A move to another library or another title folder gives a file another media item, and a
     * scan reads the subtitle before its video, so the row follows the file the scan says it
     * moved from, with its check.
     */
    public function testACheckedSubtitleMovedToAnotherTitleKeepsItsRowAndItsCheck(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        $subtitle = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));
        $this->markRow($this->arrive($subtitle));
        $row = $this->rows()[0];

        $this->softDelete($subtitle, DeleteReason::MOVED);
        $this->softDelete($video, DeleteReason::MOVED);
        $this->itemId = $this->itemOfAnotherTitle();
        mkdir($this->tempDir . '/other');
        $movedSubtitle = $this->subtitle('other/Show - S01E01.en.srt', self::cues('Hello'));
        $arrival = self::assertSucceeded($this->checks()->subtitleArrived($movedSubtitle, NewSubtitleSource::Scan, $subtitle));
        $movedVideo = $this->video('other/Show - S01E01.mkv', 'video one');
        self::assertSame(0, self::assertSucceeded($this->checks()->videoArrived($movedVideo)));

        self::assertInstanceOf(SubtitleArrival::class, $arrival);
        self::assertSame(SubtitleArrivalKind::Followed, $arrival->kind);
        self::assertSame([[$movedSubtitle, null, $row[2], $row[3], 'checked']], $this->rows());
        self::assertSame($this->itemId, RowCast::int($this->db()->querySingle('SELECT media_item_id FROM media_new_subtitles')));
        self::assertSame(0, $this->waiting());
    }

    /**
     * A video and its checked subtitle renamed together to another episode take the check with
     * the row, when the subtitle arrives after the video and when it arrives first, so a purge of
     * the episode they left keeps the check.
     */
    #[DataProvider('arrivalOrders')]
    public function testACheckedSubtitleRenamedWithItsVideoTakesItsCheckToTheNewEpisode(bool $videoFirst): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        $subtitle = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));
        $this->markRow($this->arrive($subtitle));
        $left = $this->itemId;

        $this->softDelete($subtitle, DeleteReason::MOVED);
        $this->softDelete($video, DeleteReason::MOVED);
        $this->itemId = $this->itemOfAnotherTitle();
        mkdir($this->tempDir . '/other');
        if ($videoFirst) {
            self::assertSame(0, self::assertSucceeded($this->checks()->videoArrived($this->video('other/Show - S01E02.mkv', 'video one'))));
        }
        $moved = $this->subtitle('other/Show - S01E02.en.srt', self::cues('Hello'));
        self::assertSucceeded($this->checks()->subtitleArrived($moved, NewSubtitleSource::Scan, $subtitle));
        if (!$videoFirst) {
            self::assertSame(0, self::assertSucceeded($this->checks()->videoArrived($this->video('other/Show - S01E02.mkv', 'video one'))));
        }

        $label = $videoFirst ? 'the video arrived first' : 'the subtitle arrived first';
        self::assertSame([$this->itemId], $this->checkItems(), $label . ': the check is on the episode the row moved to.');
        self::assertTrue($this->db()->exec('DELETE FROM media_files WHERE media_item_id = ' . $left . '; DELETE FROM media_items WHERE id = ' . $left), $this->db()->lastErrorMsg());
        self::assertCount(1, $this->checkItems(), $label . ': a purge of the episode left behind keeps the check.');
        self::assertSame([[$moved, null, $this->rows()[0][2], $this->rows()[0][3], 'checked']], $this->rows(), $label);
        self::assertNotNull($this->db()->querySingle('SELECT media_subtitle_check_id FROM media_new_subtitles'), $label . ': the row still names its check.');
    }

    /** @return iterable<string, array{bool}> */
    public static function arrivalOrders(): iterable
    {
        yield 'the video arrives first' => [true];
        yield 'the subtitle arrives first' => [false];
    }

    /**
     * A check that another row of the episode left behind still names stays there for that row,
     * and the row that moved gets a copy of it on its new episode.
     */
    public function testACheckAnotherRowStillNamesIsCopiedToTheNewEpisode(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        $subtitle = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));
        $this->markRow($this->arrive($subtitle));
        // A second row of the episode that names the same check, as a row listed from the whole
        // library before the first was checked can.
        $copy = $this->subtitle('Show - S01E01.eng.srt', self::cues('Hello'));
        self::assertTrue($this->db()->exec(
            'INSERT INTO media_new_subtitles (media_item_id, media_file_id, subtitle_hash, source_kind, reason_kind, listed_at, checked_at, media_subtitle_check_id)
             SELECT media_item_id, ' . $copy . ', subtitle_hash, source_kind, reason_kind, listed_at, checked_at, media_subtitle_check_id FROM media_new_subtitles',
        ), $this->db()->lastErrorMsg());
        $left = $this->itemId;

        $this->softDelete($subtitle, DeleteReason::MOVED);
        $this->itemId = $this->itemOfAnotherTitle();
        mkdir($this->tempDir . '/other');
        $this->video('other/Show - S01E02.mkv', 'video one');
        $moved = $this->subtitle('other/Show - S01E02.en.srt', self::cues('Hello'));
        self::assertSucceeded($this->checks()->subtitleArrived($moved, NewSubtitleSource::Scan, $subtitle));

        self::assertSame([$left, $this->itemId], $this->checkItems());
        $named = $this->db()->query('SELECT n.media_item_id, c.media_item_id AS check_item FROM media_new_subtitles n JOIN media_subtitle_checks c ON c.id = n.media_subtitle_check_id ORDER BY n.id');
        self::assertNotFalse($named);
        $pairs = [];
        while (($row = $named->fetchArray(SQLITE3_ASSOC)) !== false) {
            $pairs[] = [RowCast::int($row['media_item_id'] ?? null), RowCast::int($row['check_item'] ?? null)];
        }
        self::assertSame([[$this->itemId, $this->itemId], [$left, $left]], $pairs);
    }

    /** A task that rewrites a subtitle whose row still names an earlier media item finds the row by its file. */
    public function testARewriteFindsTheRowOfAFileWhoseMediaItemChanged(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $subtitle = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));
        $this->markRow($this->arrive($subtitle));
        $other = $this->itemOfAnotherTitle();
        self::assertTrue($this->db()->exec('UPDATE media_files SET media_item_id = ' . $other));
        $this->itemId = $other;

        $retimed = $this->replaceAtPath($subtitle, self::cues('Hello', '00:00:05,000'));
        $arrival = self::assertSucceeded($this->checks()->subtitleRewritten($subtitle, $retimed, SubtitleRewrite::ByTabularr));

        self::assertInstanceOf(SubtitleArrival::class, $arrival);
        self::assertCount(1, $this->rows());
        self::assertSame([$retimed, 'new', 'checked'], [$this->rows()[0][0], $this->rows()[0][3], $this->rows()[0][4]]);
    }

    public function testAVideoReplacedFromOutsidePutsTheSubtitleBackUntilItIsStillInSync(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        $this->markRow($this->arrive($this->subtitle('Show - S01E01.en.srt', self::cues('Hello'))));

        $upgrade = $this->replaceAtPath($video, 'a longer video from another release');
        $reopened = self::assertSucceeded($this->checks()->videoArrived($upgrade));

        self::assertSame(1, $reopened);
        self::assertSame(NewSubtitleReason::VideoChanged->value, $this->rows()[0][3]);
        self::assertSame(1, $this->waiting());

        $row = RowCast::int($this->db()->querySingle('SELECT id FROM media_new_subtitles'));
        self::assertSucceeded($this->checks()->markChecked([$row], SubtitleCheckKind::StillInSync));
        self::assertSame(0, $this->waiting());
        self::assertSame(['marked', 'still_in_sync'], array_column($this->checksStored(), 3));
    }

    public function testATaskThatKeepsTheTimingCarriesTheCheckToTheNewVideo(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        $this->markRow($this->arrive($this->subtitle('Show - S01E01.en.srt', self::cues('Hello'))));

        $remuxed = $this->replaceAtPath($video, 'the same video remuxed');
        $carried = self::assertSucceeded($this->checks()->videoRewritten($video, $remuxed, VideoRewrite::TimingKept));
        $reopened = self::assertSucceeded($this->checks()->videoArrived($remuxed));

        self::assertSame(1, $carried);
        self::assertSame(0, $reopened, 'A scan that finds the remux later leaves the carried check.');
        self::assertSame(0, $this->waiting());
        self::assertSame(['marked', 'carried'], array_column($this->checksStored(), 3));
    }

    /** A cut is Tabularr's own work, so a checked subtitle stays checked, and a scan that finds the cut video later leaves it. */
    public function testATaskThatCutsTheVideoKeepsTheCheck(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        $this->markRow($this->arrive($this->subtitle('Show - S01E01.en.srt', self::cues('Hello'))));

        $cut = $this->replaceAtPath($video, 'a shorter cut');
        self::assertSucceeded($this->checks()->videoRewritten($video, $cut, VideoRewrite::Cut));
        self::assertSame(0, self::assertSucceeded($this->checks()->videoArrived($cut)));

        self::assertSame(['new', 'checked'], array_slice($this->rows()[0], 3));
        self::assertSame(0, $this->waiting());
    }

    /** A video a person's script task made came from outside Tabularr, so its checked subtitle waits again. */
    public function testAVideoAScriptMadePutsTheCheckedSubtitleBack(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        $this->markRow($this->arrive($this->subtitle('Show - S01E01.en.srt', self::cues('Hello'))));

        $made = $this->replaceAtPath($video, 'a video a script made');
        self::assertSame(1, self::assertSucceeded($this->checks()->videoRewritten($video, $made, VideoRewrite::ByScript)));

        self::assertSame(['video_changed', null], array_slice($this->rows()[0], 3));
    }

    /**
     * A split cuts a multi-episode subtitle into one subtitle per part, and sends the original to
     * the trash with the video. Each part's subtitle takes the original's row with its state, so
     * the parts of a checked one are checked and those of a waiting one wait, and the original's row
     * leaves the page with its file.
     */
    #[DataProvider('checkedOrWaiting')]
    public function testEachPartOfACutSubtitleTakesTheStateOfTheOriginal(bool $checked): void
    {
        $this->video('Show - S01E01-E02.mkv', 'both episodes');
        $original = $this->subtitle('Show - S01E01-E02.en.srt', self::cues('Hello') . self::cue(2, 'Goodbye'));
        $listed = $this->arrive($original);
        if ($checked) {
            $this->markRow($listed);
        }
        $state = $checked ? 'checked' : null;
        $kind = $checked ? SubtitleArrivalKind::Followed : SubtitleArrivalKind::Waiting;
        $first = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));
        $second = $this->subtitle('Show - S01E02.en.srt', self::cue(1, 'Goodbye'));
        $this->softDelete($original, DeleteReason::CONSUMED);

        $arrivals = [
            self::assertSucceeded($this->checks()->subtitleMadeFrom([$original], $first)),
            self::assertSucceeded($this->checks()->subtitleMadeFrom([$original], $second)),
        ];

        self::assertSame([$kind, $kind], array_map(static fn(SubtitleArrival $arrival): SubtitleArrivalKind => $arrival->kind, $arrivals));
        self::assertSame([
            [$original, null, 'scan', 'new', $state],
            [$first, null, 'scan', 'new', $state],
            [$second, null, 'scan', 'new', $state],
        ], $this->rows());
        self::assertSame($checked ? 0 : 2, $this->waiting(), 'The original\'s row leaves the list with its file.');
        $again = self::assertSucceeded($this->checks()->subtitleMadeFrom([$original], $first));
        self::assertInstanceOf(SubtitleArrival::class, $again);
        self::assertSame(SubtitleArrivalKind::Followed, $again->kind, 'A part the page holds keeps its row.');
        self::assertCount(3, $this->rows());
    }

    /** @return iterable<string, array{bool}> */
    public static function checkedOrWaiting(): iterable
    {
        yield 'a checked original' => [true];
        yield 'an original that waits' => [false];
    }

    public function testThePartsOfAnIgnoredSubtitleStayIgnored(): void
    {
        $this->video('Show - S01E01-E02.mkv', 'both episodes');
        $original = $this->subtitle('Show - S01E01-E02.en.srt', self::cues('Hello'));
        $this->ignore(NewSubtitleSelection::ids([(int) $this->arrive($original)->newSubtitleId]));
        $part = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));

        $arrival = self::assertSucceeded($this->checks()->subtitleMadeFrom([$original], $part));

        self::assertInstanceOf(SubtitleArrival::class, $arrival);
        self::assertFalse($arrival->waits());
        self::assertSame(NewSubtitleStatus::Ignored, $this->statusOf((int) $arrival->newSubtitleId));
    }

    /** The page never listed the original, so its parts stay off it, because Tabularr's own work never joins the page. */
    public function testThePartsOfASubtitleThePageNeverListedStayOffThePage(): void
    {
        $this->video('Show - S01E01-E02.mkv', 'both episodes');
        $original = $this->subtitle('Show - S01E01-E02.en.srt', self::cues('Hello'));
        $part = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));

        $arrival = self::assertSucceeded($this->checks()->subtitleMadeFrom([$original], $part));

        self::assertInstanceOf(SubtitleArrival::class, $arrival);
        self::assertSame(SubtitleArrivalKind::Earlier, $arrival->kind);
        self::assertSame([], $this->rows());
    }

    /** A joined subtitle waits when the subtitle of any part waits, because nobody has checked that part of it. */
    public function testAJoinedSubtitleWaitsWhenAnyPartWaitsAndIsCheckedWhenEveryPartIs(): void
    {
        $first = $this->video('Film - cd1.mkv', 'part one');
        $second = $this->video('Film - cd2.mkv', 'part two');
        $firstEnglish = $this->subtitle('Film - cd1.en.srt', self::cues('Hello'));
        $secondEnglish = $this->subtitle('Film - cd2.en.srt', self::cues('Goodbye'));
        $firstSdh = $this->subtitle('Film - cd1.en.sdh.srt', self::cues('Hello [door]'));
        $secondSdh = $this->subtitle('Film - cd2.en.sdh.srt', self::cues('Goodbye [door]'));
        $unlisted = [$this->subtitle('Film - cd1.en.forced.srt', self::cues('Sign')), $this->subtitle('Film - cd2.en.forced.srt', self::cues('Other sign'))];
        $this->markRow($this->arrive($firstEnglish));
        $this->arrive($secondEnglish);
        $this->markRow($this->arrive($firstSdh));
        $this->markRow($this->arrive($secondSdh));
        $parts = [$first, $second, $firstEnglish, $secondEnglish, $firstSdh, $secondSdh, ...$unlisted];
        foreach ($parts as $part) {
            $this->softDelete($part, DeleteReason::JOINED);
        }
        $joined = $this->video('Film.mkv', 'both parts');
        $english = $this->subtitle('Film.en.srt', self::cues('Hello') . self::cue(2, 'Goodbye'));
        $sdh = $this->subtitle('Film.en.sdh.srt', self::cues('Hello [door]') . self::cue(2, 'Goodbye [door]'));
        $forced = $this->subtitle('Film.en.forced.srt', self::cues('Sign') . self::cue(2, 'Other sign'));

        self::assertSucceeded($this->checks()->subtitlesJoined($joined, $parts, [$english, $sdh, $forced]));

        self::assertSame([[$english, null, 'scan', 'new', null], [$sdh, null, 'scan', 'new', 'checked']], array_slice($this->rows(), 4), 'The forced one, which the page never listed, stays off it.');
        self::assertSame(0, self::assertSucceeded($this->checks()->videoArrived($joined)), 'A scan that finds the joined video later leaves the check.');
    }

    /** A subtitle written again as another file, whose original went to the trash, takes the original's row. */
    public function testASubtitleWrittenAgainAsAnotherFileTakesTheRowOfTheFirst(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $original = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));
        $this->arrive($original);
        $cover = $this->subtitle('Show - S01E01.en.ass', 'a cover script');
        $this->softDelete($original, DeleteReason::TRASHED);

        self::assertSucceeded($this->checks()->fileSplit($original, [$cover], VideoRewrite::TimingKept));

        self::assertSame([$cover, null, 'scan', 'new', null], $this->rows()[1]);
        self::assertSame(1, $this->waiting());
    }

    /** A move is Tabularr's own work, so a subtitle the page never listed stays off it under its new title, and a listed one takes its row along, even while List New Subtitles is off. */
    public function testAMovedSubtitleTakesItsRowAlongAndAddsNone(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $listed = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));
        $this->arrive($listed);
        $unlisted = $this->subtitle('Show - S01E01.en.sdh.srt', self::cues('Hello [door]'));
        $this->itemId = $this->itemOfAnotherTitle();
        $this->listing = false;

        $moved = $this->renameFile($listed, 'Other - S01E01.en.srt', DeleteReason::MOVED);
        self::assertSucceeded($this->checks()->subtitleFollowed($moved, $listed));
        $other = $this->renameFile($unlisted, 'Other - S01E01.en.sdh.srt', DeleteReason::MOVED);
        self::assertSucceeded($this->checks()->subtitleFollowed($other, $unlisted));

        self::assertSame([[$moved, null, 'scan', 'new', null]], $this->rows());
    }

    /**
     * A task wrote a subtitle where one the page listed had been, and the page never listed the new
     * one, so a scan that finds it with another date alone leaves it off. New bytes from outside
     * at the same path do arrive.
     */
    public function testAScanThatFindsATasksSubtitleWithAnotherDateLeavesItOff(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $outside = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));
        $this->arrive($outside);
        $extracted = $this->replaceAtPath($outside, self::cues('Extracted'));

        $dated = $this->replaceAtPath($extracted, self::cues('Extracted'));
        self::assertSame(SubtitleArrivalKind::Earlier, $this->arrive($dated)->kind);
        self::assertSame(0, $this->waiting());

        $downloaded = $this->replaceAtPath($dated, self::cues('Downloaded'));
        self::assertSame(SubtitleArrivalKind::Waiting, $this->arrive($downloaded, NewSubtitleSource::Bazarr)->kind);
    }

    public function testACleaningThatKeepsTheTimingKeepsTheCheck(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $subtitle = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello') . self::cue(2, 'Visit our site'));
        $this->markRow($this->arrive($subtitle));

        $cleaned = $this->replaceAtPath($subtitle, self::cues('Hello'));
        $arrival = self::assertSucceeded($this->checks()->subtitleRewritten($subtitle, $cleaned, SubtitleRewrite::ByTabularr));
        self::assertInstanceOf(SubtitleArrival::class, $arrival);
        $again = $this->arrive($cleaned);

        self::assertSame(SubtitleArrivalKind::Followed, $again->kind, 'A scan that finds the cleaned file later leaves it checked.');
        self::assertSame(0, $this->waiting());
        self::assertSame([$cleaned], array_column($this->rows(), 0));
        self::assertSame(['marked', 'carried'], array_column($this->checksStored(), 3));
    }

    /** A person's script task is outside Tabularr, so a checked subtitle it wrote again waits as a replaced file does. */
    public function testASubtitleAScriptWroteAgainWaitsAgain(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $subtitle = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));
        $this->markRow($this->arrive($subtitle));

        $synced = $this->replaceAtPath($subtitle, self::cues('Hello', '00:00:02,000'));
        $arrival = self::assertSucceeded($this->checks()->subtitleRewritten($subtitle, $synced, SubtitleRewrite::ByScript));

        self::assertInstanceOf(SubtitleArrival::class, $arrival);
        self::assertSame(SubtitleArrivalKind::Waiting, $arrival->kind);
        self::assertSame([[$synced, null, 'scan', 'subtitle_replaced', null]], $this->rows());
    }

    /**
     * A sync in Edit Subtitles, such as Sync to Audio, is a timing change Tabularr made, and a
     * person may still want to fix something else, so the subtitle keeps waiting, under the
     * content the sync wrote, which is the key the page reads the row's alerts by.
     */
    public function testASyncFromEditSubtitlesLeavesAWaitingSubtitleWaitingAsItIsAfterTheSync(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $subtitle = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));
        $this->arrive($subtitle);

        $synced = $this->replaceAtPath($subtitle, self::cues('Hello', '00:00:03,000'));
        self::assertSucceeded($this->checks()->fileRewritten($subtitle, $synced, VideoRewrite::TimingKept, TaskSubtitleTiming::subtitle(SyncSubtitleFiles::class)));

        self::assertSame(1, $this->waiting(), 'Only a person marks a subtitle as checked.');
        self::assertSame([[$synced, null, 'scan', 'new', null]], $this->rows());
        self::assertSame([], $this->checksStored());
        self::assertSame(SubtitleContentHash::ofBytes(self::cues('Hello', '00:00:03,000')), RowCast::string($this->db()->querySingle('SELECT subtitle_hash FROM media_new_subtitles')));
    }

    /** A sync is Tabularr's own work, so a subtitle a person checked stays checked, on the content the sync wrote. */
    public function testASyncFromEditSubtitlesKeepsACheckedSubtitleChecked(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $subtitle = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));
        $this->markRow($this->arrive($subtitle));

        $synced = $this->replaceAtPath($subtitle, self::cues('Hello', '00:00:03,000'));
        self::assertSucceeded($this->checks()->fileRewritten($subtitle, $synced, VideoRewrite::TimingKept, TaskSubtitleTiming::subtitle(SyncSubtitleFiles::class)));

        self::assertSame(0, $this->waiting());
        self::assertSame([[$synced, null, 'scan', 'new', 'checked']], $this->rows());
        self::assertSame(['marked', 'carried'], array_column($this->checksStored(), 3));
    }

    /** A check that a timing saved in Edit Subtitles stored still counts, because a person's action made it. */
    public function testACheckStoredByATimingSavedInEditSubtitlesStillCounts(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $subtitle = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));
        $this->markRow($this->arrive($subtitle));
        self::assertTrue($this->db()->exec("UPDATE media_subtitle_checks SET check_kind = 'timing_saved'"));

        $this->softDelete($subtitle, DeleteReason::TRASHED);
        $again = $this->subtitle('Show - S01E01.eng.srt', self::cues('Hello'));
        $arrival = $this->arrive($again, NewSubtitleSource::Bazarr);

        self::assertSame(SubtitleArrivalKind::Followed, $arrival->kind);
        self::assertSame(0, $this->waiting());
    }

    /**
     * New Subtitles lists the subtitles that arrive and those changed from outside Tabularr, and a
     * timing change Tabularr makes is neither, so a sync in Edit Subtitles or a retime task adds
     * no subtitle the page never listed, while a subtitle the page lists stays on it, waiting.
     */
    public function testATimingChangeTabularrMadeAddsNoSubtitleThePageNeverListedAndAListedOneStaysWaiting(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $subtitle = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));

        $synced = $this->replaceAtPath($subtitle, self::cues('Hello', '00:00:03,000'));
        self::assertSucceeded($this->checks()->fileRewritten($subtitle, $synced, VideoRewrite::TimingKept, TaskSubtitleTiming::subtitle(SyncSubtitleFiles::class)));
        $retimed = $this->replaceAtPath($synced, self::cues('Hello', '00:00:04,000'));
        self::assertSucceeded($this->checks()->subtitleRewritten($synced, $retimed, SubtitleRewrite::ByTabularr));

        self::assertSame([], $this->rows(), 'Neither the sync nor the retime adds the subtitle.');
        self::assertSame([], $this->checksStored());

        $this->arrive($retimed);
        $again = $this->replaceAtPath($retimed, self::cues('Hello', '00:00:05,000'));
        self::assertSucceeded($this->checks()->fileRewritten($retimed, $again, VideoRewrite::TimingKept, TaskSubtitleTiming::subtitle(SyncSubtitleFiles::class)));

        self::assertSame([[$again, null, 'scan', 'new', null]], $this->rows(), 'A listed subtitle stays on the page.');
        self::assertSame(1, $this->waiting(), 'Only a person marks a subtitle as checked.');
    }

    public function testTheContentOfATrashedSubtitleComesBackChecked(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $subtitle = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));
        $this->markRow($this->arrive($subtitle));

        $this->softDelete($subtitle, DeleteReason::TRASHED);
        $again = $this->subtitle('Show - S01E01.eng.srt', self::cues('Hello'));
        $arrival = $this->arrive($again, NewSubtitleSource::Bazarr);

        self::assertSame(SubtitleArrivalKind::Followed, $arrival->kind, 'The same bytes on the same video keep the check they had.');
        self::assertSame(0, $this->waiting());
        self::assertSame([$again], array_column($this->rows(), 0));
    }

    public function testAPairAlreadyCheckedInAnotherCopyArrivesChecked(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $this->markRow($this->arrive($this->subtitle('Show - S01E01.en.srt', self::cues('Hello'))));

        $this->itemId = $this->item();
        mkdir($this->tempDir . '/copy');
        $this->video('copy/Show - S01E01.mkv', 'video one');
        $arrival = $this->arrive($this->subtitle('copy/Show - S01E01.en.srt', self::cues('Hello')));

        self::assertSame(SubtitleArrivalKind::Checked, $arrival->kind, 'The same subtitle on the same video is in sync wherever the pair is.');
        self::assertSame(0, $this->waiting());
    }

    public function testEmbeddingACheckedSubtitleMovesTheCheckIntoTheTrack(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        $subtitle = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));
        $this->markRow($this->arrive($subtitle));

        $muxed = $this->replaceAtPath($video, 'the video with the subtitle inside');
        $arrival = self::assertSucceeded($this->checks()->subtitleEmbedded($subtitle, $muxed, 3, 'track-key'));

        self::assertInstanceOf(SubtitleArrival::class, $arrival);
        self::assertSame(SubtitleArrivalKind::Checked, $arrival->kind);
        self::assertContains([$muxed, 3, 'scan', 'new', 'checked'], $this->rows());
        self::assertSame('embedded', $this->checksStored()[1][3]);
    }

    public function testATrackWaitsOnceHoweverOftenItIsReported(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');

        $first = self::assertSucceeded($this->checks()->trackArrived($video, 2, 'track-key', NewSubtitleSource::Embedded));
        $second = self::assertSucceeded($this->checks()->trackArrived($video, 2, 'track-key', NewSubtitleSource::Embedded));

        self::assertInstanceOf(SubtitleArrival::class, $first);
        self::assertInstanceOf(SubtitleArrival::class, $second);
        self::assertSame(SubtitleArrivalKind::Waiting, $first->kind);
        self::assertSame(SubtitleArrivalKind::Followed, $second->kind);
        self::assertSame(1, $this->waiting());
    }

    public function testTheTracksOfARenamedVideoFollowItWithTheirState(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        $waiting = self::assertSucceeded($this->checks()->trackArrived($video, 2, 'first-key', NewSubtitleSource::Embedded));
        $checked = self::assertSucceeded($this->checks()->trackArrived($video, 3, 'second-key', NewSubtitleSource::Embedded));
        self::assertInstanceOf(SubtitleArrival::class, $waiting);
        self::assertInstanceOf(SubtitleArrival::class, $checked);
        $this->markRow($checked);

        $renamed = $this->renameFile($video, 'Show - S01E01 - Pilot.mkv', DeleteReason::RENAMED);
        $followed = self::assertSucceeded($this->checks()->tracksFollowed($video, $renamed));

        self::assertSame(2, $followed);
        self::assertSame([[$renamed, 2, 'embedded', 'new', null], [$renamed, 3, 'embedded', 'new', 'checked']], $this->rows());
        self::assertSame(1, $this->waiting());
    }

    public function testAFileThatIsNoSubtitleIsIgnored(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');

        self::assertSame(SubtitleArrivalKind::Ignored, $this->arrive($video)->kind);
        self::assertSame([], $this->rows());
    }

    public function testAPurgeOfTheIdentityRemovesItsRowsAndChecks(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $this->markRow($this->arrive($this->subtitle('Show - S01E01.en.srt', self::cues('Hello'))));

        self::assertTrue($this->db()->exec('DELETE FROM media_files; DELETE FROM media_items;'), $this->db()->lastErrorMsg());

        self::assertSame(0, RowCast::int($this->db()->querySingle('SELECT COUNT(*) FROM media_new_subtitles')));
        self::assertSame(0, RowCast::int($this->db()->querySingle('SELECT COUNT(*) FROM media_subtitle_checks')));
    }

    public function testAnIgnoredSubtitleStaysIgnoredWhenItsVideoChangesWhileACheckedOneWaitsAgain(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        $ignored = $this->arrive($this->subtitle('Show - S01E01.en.srt', self::cues('Hello')));
        $checked = $this->arrive($this->subtitle('Show - S01E01.en.sdh.srt', self::cues('Hello [door]')));
        $this->markRow($ignored);
        $this->markRow($checked);
        self::assertSame(1, $this->ignore(NewSubtitleSelection::ids([(int) $ignored->newSubtitleId])));

        $upgrade = $this->replaceAtPath($video, 'an upgrade from Sonarr');
        self::assertSame(1, self::assertSucceeded($this->checks()->videoArrived($upgrade)), 'Only the checked subtitle waits again.');

        self::assertSame(NewSubtitleStatus::Ignored, $this->statusOf((int) $ignored->newSubtitleId));
        self::assertSame(NewSubtitleStatus::Waiting, $this->statusOf((int) $checked->newSubtitleId));
        self::assertSame(1, $this->waiting(), 'An ignored subtitle never counts in the top bar.');
    }

    /**
     * A subtitle that still waits when its video changes is listed again, so the alerts kept from
     * the old video no longer hold and Read New Subtitles reads it, and checks it, against the new
     * video, as it does a checked subtitle that waits again. It keeps its reason, because nobody
     * checked it, so it never says that the video changed since someone did. An ignored one stays
     * as it was.
     */
    public function testASubtitleThatStillWaitsWhenItsVideoChangesIsListedAgain(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        $waiting = (int) $this->arrive($this->subtitle('Show - S01E01.en.srt', self::cues('Hello')))->newSubtitleId;
        $ignored = (int) $this->arrive($this->subtitle('Show - S01E01.en.sdh.srt', self::cues('Hello [door]')))->newSubtitleId;
        self::assertSame(1, $this->ignore(NewSubtitleSelection::ids([$ignored])));
        self::assertTrue($this->db()->exec("UPDATE media_new_subtitles SET listed_at = '2026-12-01 10:00:00'"));

        $upgrade = $this->replaceAtPath($video, 'an upgrade from Sonarr');
        self::assertSucceeded($this->checks()->videoArrived($upgrade));

        self::assertSame(NewSubtitleStatus::Waiting, $this->statusOf($waiting));
        self::assertSame(
            [$waiting => ['new', true], $ignored => ['new', false]],
            $this->listings([$waiting, $ignored]),
        );
    }

    /**
     * A subtitle that still waits when a Tabularr task cuts its video is listed again, as it is
     * when its video changes, because the alerts kept for it were read against the video before
     * the cut. It keeps its reason, because nobody checked it, and an ignored one stays as it was.
     */
    public function testASubtitleThatStillWaitsWhenATaskCutsItsVideoIsListedAgain(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        $waiting = (int) $this->arrive($this->subtitle('Show - S01E01.en.srt', self::cues('Hello')))->newSubtitleId;
        $ignored = (int) $this->arrive($this->subtitle('Show - S01E01.en.sdh.srt', self::cues('Hello [door]')))->newSubtitleId;
        self::assertSame(1, $this->ignore(NewSubtitleSelection::ids([$ignored])));
        self::assertTrue($this->db()->exec("UPDATE media_new_subtitles SET listed_at = '2026-12-01 10:00:00'"));

        $cut = $this->replaceAtPath($video, 'a shorter cut');
        self::assertSame(0, self::assertSucceeded($this->checks()->videoRewritten($video, $cut, VideoRewrite::Cut)), 'No check carries, because none was made.');
        self::assertSame(NewSubtitleStatus::Waiting, $this->statusOf($waiting));
        self::assertSame(
            [$waiting => ['new', true], $ignored => ['new', false]],
            $this->listings([$waiting, $ignored]),
        );
    }

    /**
     * The reason and whether the row was listed again since the times the test set, by row.
     *
     * @param list<int> $ids
     * @return array<int, array{string, bool}>
     */
    private function listings(array $ids): array
    {
        $found = [];
        foreach ($ids as $id) {
            $row = $this->db()->querySingle('SELECT reason_kind, listed_at FROM media_new_subtitles WHERE id = ' . $id, true);
            self::assertIsArray($row);
            $found[$id] = [RowCast::string($row['reason_kind'] ?? null), RowCast::string($row['listed_at'] ?? null) > '2026-12-01 10:00:00'];
        }

        return $found;
    }

    public function testAnIgnoredSubtitleStaysIgnoredWhenItsFileIsReplaced(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $subtitle = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));
        $row = (int) $this->arrive($subtitle)->newSubtitleId;
        $this->ignore(NewSubtitleSelection::ids([$row]));

        $replaced = $this->replaceAtPath($subtitle, self::cues('Hello, from Bazarr'));
        $arrival = $this->arrive($replaced, NewSubtitleSource::Bazarr);

        self::assertSame($row, $arrival->newSubtitleId, 'The row follows its subtitle to the new file.');
        self::assertFalse($arrival->waits(), 'An ignored subtitle raises no toast.');
        self::assertSame(NewSubtitleStatus::Ignored, $this->statusOf($row));
        self::assertSame(0, $this->waiting());
    }

    public function testStopIgnoringPutsTheRowOnWaitingAndAMarkEndsTheIgnoring(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $first = (int) $this->arrive($this->subtitle('Show - S01E01.en.srt', self::cues('Hello')))->newSubtitleId;
        $second = (int) $this->arrive($this->subtitle('Show - S01E01.en.forced.srt', self::cues('Signs')))->newSubtitleId;
        $this->markRow(new SubtitleArrival(SubtitleArrivalKind::Waiting, $first));
        self::assertSame(2, $this->ignore(NewSubtitleSelection::ids([$first, $second])));
        self::assertSame(0, $this->ignore(NewSubtitleSelection::ids([$first])), 'A row ignored already is not counted twice.');

        self::assertSame(1, self::assertSucceeded($this->checks()->stopIgnoring(NewSubtitleSelection::ids([$first]))));
        self::assertSame(1, self::assertSucceeded($this->checks()->markSelectionChecked(NewSubtitleSelection::ids([$second]), SubtitleCheckKind::Marked)));

        self::assertSame(NewSubtitleStatus::Waiting, $this->statusOf($first), 'Stop Ignoring lists the subtitle on Waiting again, whatever it was before.');
        self::assertSame(NewSubtitleStatus::Checked, $this->statusOf($second), 'The person\'s latest choice wins.');
    }

    public function testASelectionByFilterTakesEveryMatchingRowOnEveryPage(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        foreach (['en', 'en.sdh', 'en.forced', 'en.cc', 'eng'] as $i => $tag) {
            $this->arrive($this->subtitle("Show - S01E01.$tag.srt", self::cues("Line $i")));
        }
        $filter = NewSubtitleFilter::default();

        self::assertCount(2, self::assertSucceeded($this->checks()->listings($filter, 2, 0)));
        self::assertSame(5, self::assertSucceeded($this->checks()->count($filter)));
        $selection = NewSubtitleSelection::matching($filter);
        self::assertEquals(new NewSubtitleSelectionCounts(5, 0), self::assertSucceeded($this->checks()->selectionCounts($selection)));
        self::assertSame(5, $this->ignore($selection));

        self::assertEquals(new NewSubtitleCounts(0, 0, 5), self::assertSucceeded($this->checks()->statusCounts($filter)));
        self::assertSame(0, self::assertSucceeded($this->checks()->count($filter)));
        self::assertSame(5, self::assertSucceeded($this->checks()->count($filter->withStatus(NewSubtitleStatus::Ignored))));
    }

    /**
     * A task marks a selection a chunk at a time and says after each chunk how far it is, and a
     * stop keeps the chunks already marked while the rest still wait.
     */
    public function testATaskMarksASelectionAChunkAtATimeAndAStopKeepsWhatItMarked(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        foreach (['en', 'en.sdh', 'en.forced', 'en.cc', 'eng'] as $i => $tag) {
            $this->arrive($this->subtitle("Show - S01E01.$tag.srt", self::cues("Line $i")));
        }
        $selection = NewSubtitleSelection::matching(NewSubtitleFilter::default());
        $told = [];

        $marked = $this->checks()->markSelectionChecked($selection, SubtitleCheckKind::Marked, static function (int $reached, int $total) use (&$told): bool {
            $told[] = [$reached, $total];

            return $reached < 4;
        }, 2);

        self::assertSame(4, self::assertSucceeded($marked));
        self::assertSame([[2, 5], [4, 5]], $told);
        self::assertEquals(new NewSubtitleCounts(1, 4, 0), self::assertSucceeded($this->checks()->statusCounts(NewSubtitleFilter::default())));

        self::assertSame(1, self::assertSucceeded($this->checks()->markSelectionChecked($selection, SubtitleCheckKind::Marked, static fn(): bool => true, 2)), 'A second run takes the subtitle that still waits.');
    }

    public function testASubtitleInALanguageNotListedNeverReachesThePage(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');

        self::assertSame(SubtitleArrivalKind::LeftOut, $this->arrive($this->subtitle('Show - S01E01.pt.srt', self::cues('Olá')))->kind);
        self::assertSame(SubtitleArrivalKind::Waiting, $this->arrive($this->subtitle('Show - S01E01.srt', self::cues('No tag')))->kind);
        $this->noLanguage = false;
        self::assertSame(SubtitleArrivalKind::LeftOut, $this->arrive($this->subtitle('Show - S01E01.default.srt', self::cues('Still no tag')))->kind);
        self::assertSame(SubtitleArrivalKind::Waiting, $this->arrive($this->subtitle('Show - S01E01.English.srt', self::cues('Hello')))->kind);

        self::assertSame(1, $this->waiting(), 'The subtitle with no language listed before leaves the page with the switch.');
        self::assertSame(['EN'], array_map(static fn(NewSubtitleListing $row): ?string => $row->language, self::assertSucceeded($this->checks()->listings(NewSubtitleFilter::default(), 50, 0))));
    }

    public function testALanguageTakenOutOfTheListLeavesThePageAndComesBackWithItsState(): void
    {
        $this->languages = 'en,pt';
        $this->video('Show - S01E01.mkv', 'video one');
        $this->arrive($this->subtitle('Show - S01E01.en.srt', self::cues('Hello')));
        $portuguese = (int) $this->arrive($this->subtitle('Show - S01E01.pt.srt', self::cues('Olá')))->newSubtitleId;
        $this->ignore(NewSubtitleSelection::ids([$portuguese]));

        $this->languages = 'en';
        self::assertSame(0, $this->ignore(NewSubtitleSelection::matching(NewSubtitleFilter::fromInput(['status' => 'ignored']))), 'A row the settings leave out is in no selection.');
        self::assertSame(1, self::assertSucceeded($this->checks()->count(NewSubtitleFilter::default()->withStatus(null))));

        $this->languages = 'EN, Portuguese';
        self::assertSame(NewSubtitleStatus::Ignored, $this->statusOf($portuguese));
        self::assertSame(2, self::assertSucceeded($this->checks()->count(NewSubtitleFilter::default()->withStatus(null))));
    }

    public function testTheFilterNarrowsByLanguageOriginAndSearch(): void
    {
        $this->languages = 'en,pt,fr';
        $video = $this->video('Show - S01E01.mkv', 'video one');
        $this->arrive($this->subtitle('Show - S01E01.en.srt', self::cues('Hello')));
        $this->arrive($this->subtitle('Show - S01E01.en.sdh.srt', self::cues('Hello [door]')));
        $this->arrive($this->subtitle('Show - S01E01.pt.srt', self::cues('Olá')));
        $this->arrive($this->subtitle('Show - S01E01 100%_done.srt', self::cues('No language')));
        self::assertSucceeded($this->checks()->trackArrived($video, 3, 'track-key', NewSubtitleSource::Embedded));
        $count = fn(array $input): int => self::assertSucceeded($this->checks()->count(NewSubtitleFilter::fromInput($input)));

        self::assertSame(5, $count([]));
        self::assertSame(2, $count(['languages' => ['en']]));
        self::assertSame(3, $count(['languages' => ['pt', 'none', 'xx-not-a-code']]), 'Portuguese, the file with no language, and the track, which names none here.');
        self::assertSame(1, $count(['origin' => 'embedded']));
        self::assertSame(1, $count(['q' => '100%_']), 'A percent sign and an underscore are searched for as they are written.');
        self::assertSame(0, $count(['q' => '100%x']));
        self::assertSame(0, $count(['show' => 'movies']));
        self::assertSame(
            [['EN', 2], [null, 2], ['PT', 1]],
            array_map(static fn($language): array => [$language->code, $language->count], self::assertSucceeded($this->checks()->languageCounts(NewSubtitleFilter::fromInput(['languages' => ['pt']])))),
            'The language counts leave the filter\'s own languages out.',
        );

        $this->embedded = false;
        self::assertSame(5, $count([]), 'A track the page lists stays when List Embedded Subtitles is turned off, because the switch decides only which tracks arrive.');
        self::assertSame(1, $count(['origin' => NewSubtitleOrigin::Embedded->value]));
    }

    /**
     * A VobSub file with several languages is one row that names each of them, whatever its file
     * name says, so Languages to List keeps it for any of them, and the filter and its counts find
     * it by any. A file with one language goes by its name.
     */
    public function testAVobSubFileIsListedAndFoundByEachOfItsLanguages(): void
    {
        $this->languages = 'fr';
        $this->video('Show - S01E01.mkv', 'video one');
        $this->subtitle('Show - S01E01.en.sub', 'pictures');
        $both = $this->subtitle('Show - S01E01.en.idx', self::index('en', 'fr', 'de'));
        $this->subtitle('Show - S01E01.sub', 'pictures too');
        $one = $this->subtitle('Show - S01E01.idx', self::index('fr'));
        $this->subtitle('Show - S01E01.es.sub', 'more pictures');
        $other = $this->subtitle('Show - S01E01.es.idx', self::index('es', 'pt'));

        self::assertSame(SubtitleArrivalKind::Waiting, $this->arrive($both)->kind, 'French is in the list, and the name says English.');
        self::assertSame(SubtitleArrivalKind::Waiting, $this->arrive($one)->kind, 'A file with one language goes by its name, which says none.');
        self::assertSame(SubtitleArrivalKind::LeftOut, $this->arrive($other)->kind);
        $this->noLanguage = false;
        self::assertSame(['EN,FR,DE'], $this->languagesShown());
        self::assertSame(1, $this->waiting());

        $this->languages = 'pt';
        self::assertSame([], $this->languagesShown(), 'No language of the file is in the list any more.');
        self::assertSame(0, $this->waiting());
        self::assertSame(1, $this->listLibrary()->listed(), 'A listing of the library finds the Portuguese file by what it holds.');

        $this->languages = 'en,fr,de,es,pt';
        $this->arrive($this->subtitle('Show - S01E01.fr.srt', self::cues('Bonjour')));
        $count = fn(array $input): int => self::assertSucceeded($this->checks()->count(NewSubtitleFilter::fromInput($input)));
        self::assertSame([3, 2, 1, 1, 0], [$count([]), $count(['languages' => ['fr']]), $count(['languages' => ['de', 'en']]), $count(['languages' => ['pt']]), $count(['languages' => ['ja']])]);
        self::assertSame(
            [['FR', 2], ['DE', 1], ['EN', 1], ['ES', 1], ['PT', 1]],
            array_map(static fn($language): array => [$language->code, $language->count], self::assertSucceeded($this->checks()->languageCounts(NewSubtitleFilter::default()))),
        );
        self::assertSame(1, $this->ignore(NewSubtitleSelection::matching(NewSubtitleFilter::fromInput(['languages' => ['de']]))), 'A selection by language holds the file too.');
    }

    /**
     * A row from before the page named every language gets them from the file, while its check and
     * its ignoring stay. A file that cannot be read, as on a drive that is away, keeps the language
     * of its name, is counted as unread, and starts no run by itself, and a run that another subtitle
     * or a person started reads it once it is back.
     */
    public function testARowOfAVobSubFileListedEarlierGetsTheLanguagesOfItsFile(): void
    {
        $this->languages = 'en,fr';
        $this->video('Show - S01E01.mkv', 'video one');
        $ids = [];
        foreach (['checked' => ['en', 'fr'], 'ignored' => ['fr', 'en'], 'away' => ['en', 'fr', 'de'], 'one' => ['fr']] as $name => $codes) {
            $this->subtitle("Show - S01E01 {$name}.en.sub", "pictures {$name}");
            $ids[$name] = (int) $this->arrive($this->subtitle("Show - S01E01 {$name}.en.idx", self::index(...$codes)))->newSubtitleId;
        }
        self::assertSucceeded($this->checks()->markChecked([$ids['checked']], SubtitleCheckKind::Marked));
        $this->ignore(NewSubtitleSelection::ids([$ids['ignored']]));
        self::assertTrue($this->db()->exec("UPDATE media_new_subtitles SET language = 'EN', owes_languages = 1"));
        rename($this->tempDir . '/Show - S01E01 away.en.idx', $this->tempDir . '/away');
        $goesOn = static fn(): bool => true;

        self::assertTrue(self::assertSucceeded($this->checks()->owesLanguages()));
        self::assertSame(['read' => [], 'unread' => 0], self::assertSucceeded($this->checks()->readOwedLanguages(static fn(): bool => false)), 'A run that has to stop reads nothing.');
        self::assertSame(['read' => [$ids['checked'], $ids['ignored'], $ids['one']], 'unread' => 1], self::assertSucceeded($this->checks()->readOwedLanguages($goesOn)));
        self::assertSame(['EN,FR', 'FR,EN', 'EN', 'EN'], $this->languagesShown());
        self::assertSame([NewSubtitleStatus::Checked, NewSubtitleStatus::Ignored], [$this->statusOf($ids['checked']), $this->statusOf($ids['ignored'])]);
        self::assertFalse(self::assertSucceeded($this->checks()->owesLanguages()), 'The file that is away starts no run after run.');
        self::assertSame(['read' => [], 'unread' => 1], self::assertSucceeded($this->checks()->readOwedLanguages($goesOn)), 'A run that starts for another reason looks for it again.');

        rename($this->tempDir . '/away', $this->tempDir . '/Show - S01E01 away.en.idx');
        self::assertSame(['read' => [$ids['away']], 'unread' => 0], self::assertSucceeded($this->checks()->readOwedLanguages($goesOn)));
        self::assertSame(['read' => [], 'unread' => 0], self::assertSucceeded($this->checks()->readOwedLanguages($goesOn)));
        self::assertFalse(self::assertSucceeded($this->checks()->owesLanguages()));
        self::assertSame(['EN,FR', 'FR,EN', 'EN,FR,DE', 'EN'], $this->languagesShown());
    }

    /** A VobSub index with one picture of each language. */
    private static function index(string ...$codes): string
    {
        return implode('', array_map(static fn(string $code, int $at): string => "id: {$code}, index: {$at}\ntimestamp: 00:00:0{$at}:000, filepos: 00000000{$at}\n", array_values($codes), array_keys(array_values($codes))));
    }

    /** @return list<string|null> The languages of every row the settings keep, in the order the rows were listed. */
    private function languagesShown(): array
    {
        $rows = self::assertSucceeded($this->checks()->listings(NewSubtitleFilter::default()->withStatus(null), 50, 0));
        usort($rows, static fn(NewSubtitleListing $a, NewSubtitleListing $b): int => $a->id <=> $b->id);

        return array_map(static fn(NewSubtitleListing $row): ?string => $row->language, $rows);
    }

    public function testMoveToTrashTakesOnlyTheFilesOfASelection(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        $subtitle = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));
        $this->arrive($subtitle);
        self::assertSucceeded($this->checks()->trackArrived($video, 3, 'track-key', NewSubtitleSource::Embedded));
        $all = NewSubtitleSelection::matching(NewSubtitleFilter::default());

        self::assertEquals(new NewSubtitleSelectionCounts(1, 1), self::assertSucceeded($this->checks()->selectionCounts($all)));
        self::assertSame([$subtitle], self::assertSucceeded($this->checks()->trashFileIds($all)));
    }

    public function testListingALibraryReadsTheLanguageSettingsAndSaysWhatItLeftOut(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $english = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));
        $this->subtitle('Show - S01E01.fr.srt', self::cues('Bonjour'));
        $this->subtitle('Show - S01E01.de.srt', self::cues('Hallo'));
        $this->subtitle('Show - S01E01.srt', self::cues('No tag'));
        $this->noLanguage = false;
        $this->embedded = false;

        $listed = $this->listLibrary();

        self::assertEquals(new ExistingSubtitlesListed('Series', 1, 0, 2, 1, 0), $listed);
        self::assertSame(
            NameMark::fromStars('1 external subtitle of Series is listed on the *New Subtitles* page. 2 subtitles in other languages and 1 subtitle that names no language were left out.'),
            $listed->sentence(),
        );
        self::assertSame([[$english, null, 'library', 'new', null]], $this->rows());
    }

    /** All Libraries lists every library the menu offers and adds up what each listed and left out. */
    public function testListingEveryLibraryAddsUpEachOne(): void
    {
        $this->video('Show - S01E01.mkv', 'video one');
        $english = $this->subtitle('Show - S01E01.en.srt', self::cues('Hello'));
        $this->subtitle('Show - S01E01.fr.srt', self::cues('Bonjour'));
        $this->embedded = false;

        $listed = self::assertSucceeded($this->checks()->listEveryLibrary());

        self::assertEquals(new ExistingSubtitlesListed('', 1, 0, 1, 0, 0, everyLibrary: true), $listed);
        self::assertSame(NameMark::fromStars('1 external subtitle of all libraries is listed on the *New Subtitles* page. 1 subtitle in another language was left out.'), $listed->sentence());
        self::assertSame([[$english, null, 'library', 'new', null]], $this->rows());
    }

    private function ignore(NewSubtitleSelection $selection): int
    {
        return RowCast::int(self::assertSucceeded($this->checks()->ignore($selection)));
    }

    private function statusOf(int $newSubtitleId): NewSubtitleStatus
    {
        $rows = self::assertSucceeded($this->checks()->listingsByIds([$newSubtitleId]));
        self::assertIsArray($rows);
        self::assertCount(1, $rows);
        self::assertInstanceOf(NewSubtitleListing::class, $rows[0]);

        return $rows[0]->status();
    }

    private function listLibrary(): ExistingSubtitlesListed
    {
        $listed = self::assertSucceeded($this->checks()->listLibrary($this->libraryId));
        self::assertInstanceOf(ExistingSubtitlesListed::class, $listed);

        return $listed;
    }

    private function arrive(int $mediaFileId, NewSubtitleSource $source = NewSubtitleSource::Scan): SubtitleArrival
    {
        $arrival = self::assertSucceeded($this->checks()->subtitleArrived($mediaFileId, $source));
        self::assertInstanceOf(SubtitleArrival::class, $arrival);

        return $arrival;
    }

    private function markRow(SubtitleArrival $arrival): void
    {
        self::assertNotNull($arrival->newSubtitleId);
        self::assertSame(1, self::assertSucceeded($this->checks()->markChecked([$arrival->newSubtitleId], SubtitleCheckKind::Marked)));
    }

    private function waiting(): int
    {
        return RowCast::int(self::assertSucceeded($this->checks()->waitingCount()));
    }

    /** @return list<array{0: int, 1: int|null, 2: string, 3: string, 4: string|null}> Each row's file, track, source, reason, and whether it is checked. */
    private function rows(): array
    {
        $rows = [];
        $result = $this->db()->query('SELECT media_file_id, track_number, source_kind, reason_kind, checked_at FROM media_new_subtitles ORDER BY id');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = [
                RowCast::int($row['media_file_id'] ?? null),
                RowCast::nullableInt($row['track_number'] ?? null),
                RowCast::string($row['source_kind'] ?? null),
                RowCast::string($row['reason_kind'] ?? null),
                RowCast::nullableString($row['checked_at'] ?? null) === null ? null : 'checked',
            ];
        }

        return $rows;
    }

    /** @return list<int> The media item of each check, in the order the checks were made. */
    private function checkItems(): array
    {
        $items = [];
        $result = $this->db()->query('SELECT media_item_id FROM media_subtitle_checks ORDER BY id');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $items[] = RowCast::int($row['media_item_id'] ?? null);
        }

        return $items;
    }

    /** @return list<array{0: string, 1: string, 2: int, 3: string}> Each check's subtitle hash, video edge hash, video size, and kind. */
    private function checksStored(): array
    {
        $checks = [];
        $result = $this->db()->query('SELECT subtitle_hash, video_edge_hash, video_size, check_kind FROM media_subtitle_checks ORDER BY id');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $checks[] = [
                RowCast::string($row['subtitle_hash'] ?? null),
                bin2hex(RowCast::string($row['video_edge_hash'] ?? null)),
                RowCast::int($row['video_size'] ?? null),
                RowCast::string($row['check_kind'] ?? null),
            ];
        }

        return $checks;
    }

    private static function cues(string $text, string $start = '00:00:01,000'): string
    {
        return "1\n$start --> 00:00:04,000\n$text\n\n";
    }

    private static function cue(int $number, string $text): string
    {
        return "$number\n00:00:05,000 --> 00:00:06,000\n$text\n\n";
    }

    /** A subtitle of about 300 KB whose one changing time sits in its middle. */
    private static function largeCues(string $middleStart): string
    {
        $filler = '';
        for ($i = 1; $i <= 3000; $i++) {
            $filler .= "$i\n00:00:01,000 --> 00:00:02,000\nA line of dialogue that pads the subtitle file\n\n";
        }

        return $filler . "3001\n$middleStart --> 00:10:02,000\nThe line in the middle\n\n" . $filler;
    }

    private function item(): int
    {
        $this->db()->exec("INSERT INTO media_titles (title, title_path, kind, created_at, updated_at) VALUES ('Show', '" . $this->tempDir . "', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $title = $this->db()->lastInsertRowID();
        $this->db()->exec("INSERT INTO libraries (name, kind) VALUES ('Series', 'library')");
        $this->libraryId = $this->db()->lastInsertRowID();
        $this->db()->exec("INSERT INTO media_items (media_title_id, kind, created_at, updated_at) VALUES ($title, 'media', '" . self::NOW . "', '" . self::NOW . "')");

        return $this->db()->lastInsertRowID();
    }

    private function itemOfAnotherTitle(): int
    {
        $this->db()->exec("INSERT INTO media_titles (title, title_path, kind, created_at, updated_at) VALUES ('Show', '" . $this->tempDir . "/other', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $title = $this->db()->lastInsertRowID();
        $this->db()->exec("INSERT INTO media_items (media_title_id, kind, created_at, updated_at) VALUES ($title, 'media', '" . self::NOW . "', '" . self::NOW . "')");

        return $this->db()->lastInsertRowID();
    }

    private function video(string $name, string $bytes): int
    {
        return $this->file($name, $bytes);
    }

    private function subtitle(string $name, string $bytes): int
    {
        return $this->file($name, $bytes);
    }

    /** Writes the file and its live `media_files` row, with its edge hash as a scan reads it. */
    private function file(string $name, string $bytes): int
    {
        $path = $this->tempDir . '/' . $name;
        self::assertNotFalse(file_put_contents($path, $bytes));

        return $this->row($path, strlen($bytes));
    }

    private function row(string $path, int $size): int
    {
        $edge = self::assertSucceeded((new EdgeHashProcessor(self::createStub(LoggerInterface::class)))->calculate($path));
        $statement = $this->db()->prepare(
            'INSERT INTO media_files (media_item_id, library_id, file_path, filename, file_extension, file_size, edge_hash, file_mtime, created_at)
             VALUES (:item, :library, :path, :name, :ext, :size, :edge, 1, :now)',
        );
        self::assertNotFalse($statement);
        $statement->bindValue(':item', $this->itemId, SQLITE3_INTEGER);
        $statement->bindValue(':library', $this->libraryId, SQLITE3_INTEGER);
        $statement->bindValue(':path', $path, SQLITE3_TEXT);
        $statement->bindValue(':name', basename($path), SQLITE3_TEXT);
        $statement->bindValue(':ext', pathinfo($path, PATHINFO_EXTENSION), SQLITE3_TEXT);
        $statement->bindValue(':size', $size, SQLITE3_INTEGER);
        $statement->bindValue(':edge', $edge, SQLITE3_BLOB);
        $statement->bindValue(':now', self::NOW, SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());

        return $this->db()->lastInsertRowID();
    }

    /** Renames the file on disk, and records the rename as a scan does: a new row, and the old one soft-deleted. */
    private function renameFile(int $mediaFileId, string $newName, string $reason): int
    {
        $old = $this->pathOf($mediaFileId);
        $new = $this->tempDir . '/' . $newName;
        self::assertTrue(rename($old, $new));
        $this->softDelete($mediaFileId, $reason);
        $size = filesize($new);
        self::assertNotFalse($size);

        return $this->row($new, $size);
    }

    /** Writes new bytes at the file's path, and records the change as a scan does. */
    private function replaceAtPath(int $mediaFileId, string $bytes): int
    {
        $path = $this->pathOf($mediaFileId);
        self::assertNotFalse(file_put_contents($path, $bytes));
        $this->softDelete($mediaFileId, DeleteReason::CHANGED);

        return $this->row($path, strlen($bytes));
    }

    private function softDelete(int $mediaFileId, string $reason): void
    {
        $statement = $this->db()->prepare('UPDATE media_files SET deleted_at = :now, deleted_reason = :reason WHERE id = :id');
        self::assertNotFalse($statement);
        $statement->bindValue(':now', self::NOW, SQLITE3_TEXT);
        $statement->bindValue(':reason', $reason, SQLITE3_TEXT);
        $statement->bindValue(':id', $mediaFileId, SQLITE3_INTEGER);
        self::assertNotFalse($statement->execute());
    }

    private function pathOf(int $mediaFileId): string
    {
        return RowCast::string($this->db()->querySingle("SELECT file_path FROM media_files WHERE id = $mediaFileId"));
    }

    private function edgeHashOf(int $mediaFileId): string
    {
        return bin2hex(RowCast::string($this->db()->querySingle("SELECT edge_hash FROM media_files WHERE id = $mediaFileId")));
    }

    private function checks(): SubtitleChecks
    {
        $logger = self::createStub(LoggerInterface::class);

        return new SubtitleChecks(
            new SubtitleCheckRepository($this->mainDatabase(), $logger, new SqliteRunnerFactory()),
            new SubtitleContentHash(),
            new EdgeHashProcessor($logger),
            $this->settings(),
            new ResultHandler($logger),
            new SubtitleLanguageFromName(new LanguageUtils(), new LanguageMatcher(new LanguageUtils())),
            new LanguageUtils(),
            new VobSubLanguages(new LanguageUtils()),
        );
    }

    /** The settings the service reads, as the test sets them. */
    private function settings(): Config
    {
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturnCallback(fn(string $key): bool => match ($key) {
            SubtitleChecks::ENABLED_SETTING => $this->listing,
            SubtitleChecks::LIST_NO_LANGUAGE_SETTING => $this->noLanguage,
            SubtitleChecks::LIST_EMBEDDED_SETTING => $this->embedded,
            default => false,
        });
        $config->method('settingString')->willReturnCallback(fn(string $key): string => $key === SubtitleChecks::LANGUAGES_SETTING ? $this->languages : '');

        return $config;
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
