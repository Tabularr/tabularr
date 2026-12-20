<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Automatic\AutomaticSettings;
use App\Config\Config;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileRepository;
use App\Library\Libraries\LibraryRepository;
use App\Library\Models\MediaFile;
use App\Library\Restore\TrashSourceResolver;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\History\MediaInfoHistory;
use App\MediaInfo\History\MediaInfoSnapshot;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Parsing\MediaInfoJsonParser;
use App\MediaInfo\Parsing\MusicTagNormalizer;
use App\Streaming\HlsSubject;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputLocator;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\TrackEdit\TrackPropertyReverter;
use App\Tasks\TrackEdit\TrackRevertCheck;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\RemoveNonEnglishSubtitles;
use App\Web\Controllers\FileCompareController;
use App\Web\Http\Request;
use App\Web\Presenters\MediaHistoryPresenter;
use App\Web\Presenters\MediaInfoCompare\CompareFieldCatalog;
use App\Web\Presenters\MediaInfoCompare\MediaInfoComparePresenter;
use App\Web\Presenters\StagedChangesPresenter;
use App\Web\Services\Files\MediaInfoVersionReader;
use App\Web\Services\Files\NfoCompareReader;
use App\Web\Services\Files\PlaybackSource;
use App\Web\Services\Files\PlaybackSubjects;
use App\Web\Services\Files\SubtitleOutputCompareReader;
use App\Web\Services\MediaTableService;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedSettingsConfig;
use Tests\Support\Files\FileLookup;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MediaInfo\ReadsCompareProbes;
use Tests\Support\Subtitles\SubtitleCompareReaderFactory;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;
use Tests\Support\TrashLocationsFactory;
use Tests\Support\Web\CheckedViewRenderer;

/** The compare dialog for two versions of one file, and its refusals. */
final class FileCompareControllerTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use ReadsCompareProbes;

    private string $live = '';
    private string $copy = '';

    public function testTwoVersionsOfOneSubtitleOpenTheirDiffWithTheTaskThatMadeTheNewer(): void
    {
        $html = $this->controller()->compare(self::request(1, 2))->getBody();

        self::assertStringContainsString('Clean Subtitle Files', $html);
        self::assertStringContainsString('<span>In trash</span>', $html);
        self::assertStringContainsString('<span>Current file</span>', $html);
        self::assertStringContainsString('data-diff-key="1-2"', $html);
        self::assertStringContainsString('<del>l</del>', $html);
    }

    /**
     * The task wrote the second version, which was then renamed twice, so nothing is kept for the row the
     * button names. The dialog reads the live file and names it, and still names the task.
     */
    public function testAVersionThatWasRenamedLaterIsReadFromItsFileAndKeepsTheTaskThatMadeIt(): void
    {
        foreach ([[31, 32], [31, 33], [31, 34]] as [$before, $after]) {
            $html = $this->controller()->compare(self::request($before, $after))->getBody();

            self::assertStringContainsString('<del>l</del>', $html);
            self::assertStringContainsString('<span>Clean Subtitle Files</span>', $html);
            self::assertStringContainsString('Episode - Pilot.en.srt', $html);
            self::assertStringNotContainsString('Episode renamed once.en.srt', $html);
            self::assertStringContainsString('<span>Current file</span>', $html);
        }
    }

    /** A video renamed after its run is read from the row of its new name, whose MediaInfo the library holds. */
    public function testAVideoThatWasRenamedLaterIsReadFromItsNewRow(): void
    {
        $html = $this->controller()->compare(self::request(41, 42))->getBody();

        self::assertStringContainsString('data-diff-mount="mediainfo-compare"', $html);
        self::assertStringContainsString('<span>Remove Subtitles in Other Languages</span>', $html);
        self::assertStringContainsString('Episode - Pilot.mkv', $html);
    }

    /** A part that was renamed after the split is read from the row of its new name. */
    public function testAPartThatWasRenamedAfterTheSplitIsReadFromItsNewRow(): void
    {
        $html = $this->controller(partRenamed: true)->compare(self::request(21, 23))->getBody();

        self::assertStringContainsString('Part 2 - Pilot.mkv', $html);
        self::assertStringContainsString('<span>Part 2 of 2</span>', $html);
        self::assertStringContainsString('<div class="compare-diff" data-compare-part="1">', $html);
        self::assertStringNotContainsString('cannot be compared', $html);
    }

    public function testAFileOutsideTheHistoryIsRefused(): void
    {
        $html = $this->controller()->compare(self::request(1, 99))->getBody();

        self::assertStringContainsString('These two files are not versions of one file.', $html);
        self::assertStringNotContainsString('compare-diff', $html);
    }

    /**
     * A history the database did not answer about says so, because "not versions of one file"
     * would be a statement about the two files that nothing read.
     */
    public function testAHistoryReadThatFailsSaysTheDatabaseDidNotAnswer(): void
    {
        $failure = Result::databaseFailure('SQLITE_BUSY');

        $html = $this->controller(historyRead: $failure)->compare(self::request(1, 2))->getBody();

        self::assertStringContainsString(ReaderMessage::of($failure), $html);
        self::assertStringNotContainsString('These two files are not versions of one file.', $html);
    }

    public function testAnOriginalThatLeftTheTrashSaysSo(): void
    {
        $controller = $this->controller();
        unlink($this->copy);

        $html = $controller->compare(self::request(1, 2))->getBody();

        self::assertStringContainsString('The Before version is no longer in the trash, so it cannot be compared.', $html);
    }

    public function testAVideoWhoseOriginalLeftTheTrashComparesFromItsSnapshot(): void
    {
        $html = $this->controller()->compare(self::request(11, 12))->getBody();

        self::assertStringContainsString('The original was removed from the trash.', $html);
        self::assertStringContainsString('<span>No longer in trash</span>', $html);
        self::assertStringContainsString('<span>Remove Subtitles in Other Languages</span>', $html);
        self::assertStringContainsString('data-diff-mount="mediainfo-compare"', $html);
        self::assertStringContainsString('data-diff-key="11-12-0"', $html);
        self::assertStringContainsString('data-fold-noun="unchanged track|unchanged tracks" data-fold-rest="track|tracks"', $html);
        self::assertStringContainsString('data-reveal-label="Show General" data-fold-name="General"', $html);
        self::assertSame(1, substr_count($html, 'data-fold-name='), 'A fold names General, and counts the tracks.');
        self::assertStringContainsString('class="change-list change-list--strip"', $html);
        self::assertStringContainsString('<span class="change-list__removed">', $html, 'The summary strip names the removed tracks.');
        self::assertMatchesRegularExpression('~data-kind="removed"[^>]*>\s*<div class="diff-view__cell"~', $html);
        self::assertStringContainsString('data-tooltip="The original is no longer in the trash, so only the fields kept when it was replaced can be shown."', $html);
        self::assertStringContainsString('<input type="checkbox" role="switch" data-action-change="diff-view.fields" disabled>', $html, 'All fields stays visible and off.');
        self::assertStringContainsString('The Before side is the MediaInfo kept on', $html);
        self::assertStringNotContainsString('data-action="diff-view.part"', $html, 'One After file has no part picker.');
        self::assertMatchesRegularExpression('~<button type="button" class="chip chip--sm chip--wash diff-kind--danger" aria-pressed="true"[^>]*><span class="state-dot state-dot--data" aria-hidden="true"></span>~', $html, 'A kind chip keys its tone as a status dot, as the rest of Tabularr shows a status.');
        self::assertStringNotContainsString('chip--toned', $html, 'No kind chip draws its tone as an edge, which only a diff row draws.');
        self::assertStringContainsString('<button type="button" class="chip chip--sm chip--wash" aria-pressed="false"', $html, 'The unchanged chip is pressed in the wash its strip is pressed in.');
    }

    /** A changed track's note is a callout of its own under the row, in the row's tone. */
    public function testAChangedTracksNoteIsACalloutOfItsOwn(): void
    {
        $html = $this->controller()->compare(self::request(11, 12))->getBody();

        self::assertMatchesRegularExpression(
            '~<div class="diff-view__note diff-view__note--tracks">\s*<div class="callout callout--sm diff-view__note-box"><i[^>]*></i><span class="diff-view__note-text">Changed</span>\s*<span class="track-diff__change">~',
            $html,
        );
    }

    public function testAVideoWithNeitherACopyNorASnapshotSaysWhy(): void
    {
        $html = $this->controller(snapshot: false)->compare(self::request(11, 12))->getBody();

        self::assertStringContainsString('The Before version is no longer in the trash, and its MediaInfo was not kept, so it cannot be compared.', $html);
        self::assertStringNotContainsString('compare-parts', $html);
    }

    public function testASplitShowsEveryPartAndOpensOnThePartAsked(): void
    {
        $html = $this->controller()->compare(self::request(21, 23))->getBody();

        self::assertSame(2, substr_count($html, 'data-action="diff-view.part" data-part="0"'), "Each part's bar carries the picker.");
        self::assertStringContainsString('<div class="compare-diff" data-compare-part="0" hidden>', $html);
        self::assertStringContainsString('<div class="compare-diff" data-compare-part="1">', $html);
        self::assertStringContainsString('<span>Part 2 of 2</span>', $html);
        self::assertStringContainsString('<span>Split Multi-Episode Files</span>', $html);
        self::assertStringContainsString('<dt>Split into</dt>', $html);
        self::assertStringContainsString('data-diff-key="21-23-1"', $html);
    }

    public function testAPartTheRunDidNotRecordIsRefused(): void
    {
        $html = $this->controller()->compare(self::request(21, 99))->getBody();

        self::assertStringContainsString('These two files are not versions of one file.', $html);
    }

    /** A staged output whose temp file is a link is not probed, wherever the link points. */
    public function testAStagedOutputThatIsALinkIsNotCompared(): void
    {
        $folder = $this->createTemporaryDirectory('staged-compare-link');
        mkdir($folder . '/.tmp');
        file_put_contents($folder . '/outside.mkv', 'matroska bytes');
        if (!@symlink($folder . '/outside.mkv', $folder . '/.tmp/out.mkv')) {
            self::markTestSkipped('Cannot create a file symlink here.');
        }
        $row = new StagedOutput(7, 3, 'convert', 12, 'source', 4, 5, [new StagedFile($folder . '/.tmp/out.mkv', $folder . '/out.mkv', StagedFileRole::Replacement)], 6, '2026-01-01');

        $html = $this->controller(staged: $row)->staged((new Request('GET', '/'))->withRouteParams(['id' => '7']))->getBody();

        self::assertStringContainsString('The staged output cannot be read, so it cannot be compared.', $html);
        self::assertStringNotContainsString('Staged output', $html);
    }

    /**
     * A subtitle file that waits in Staged Files opens the diff its Changes panel shows, the file
     * in the library beside the output that waits to replace it, which the Task Monitor's Files
     * list offers as Compare Before and After.
     */
    public function testAWaitingSubtitleFileOpensTheDiffTheChangesPanelShows(): void
    {
        $folder = $this->createTemporaryDirectory('staged-subtitle-compare');
        mkdir($folder . '/.tmp');
        file_put_contents($folder . '/Episode.en.srt', "1\n00:00:01,000 --> 00:00:03,000\nl don't think so.\n");
        file_put_contents($folder . '/.tmp/Episode.en.srt', "1\n00:00:01,000 --> 00:00:03,000\nI don't think so.\n");
        $row = new StagedOutput(7, 3, TaskKeys::of(CleanSubtitleFiles::class), 2, $folder . '/Episode.en.srt', 71, 5, [new StagedFile($folder . '/.tmp/Episode.en.srt', $folder . '/Episode.en.srt', StagedFileRole::InPlace)], 70, '2026-01-01');

        $html = $this->controller(staged: $row)->staged((new Request('GET', '/'))->withRouteParams(['id' => '7']))->getBody();

        self::assertStringNotContainsString('This output has no video or audio file to compare.', $html);
        self::assertStringContainsString('data-diff-key="staged-7"', $html);
        self::assertStringContainsString('<del>l</del>', $html);
        self::assertStringContainsString('<span>Staged output</span>', $html);
    }

    private static function request(int $before, int $after): Request
    {
        return (new Request('GET', '/'))->withRouteParams(['beforeId' => (string) $before, 'afterId' => (string) $after]);
    }

    /**
     * A subtitle track a run wrote is compared with the track it was made from, both read out of
     * the staged video the route names, and a pair that is one track is refused before any read.
     */
    public function testASubtitleTrackIsComparedWithTheTrackItWasMadeFromInTheStagedVideo(): void
    {
        $subjects = $this->createMock(PlaybackSubjects::class);
        $subjects->expects($this->once())->method('resolve')->with(self::anything(), PlaybackSource::StagedOutput)
            ->willReturn(HlsSubject::stagedOutput(8, 0, '/media/.tmp/Movie.mkv', static fn(): ?float => null));
        $reader = $this->createMock(SubtitleOutputCompareReader::class);
        $reader->expects($this->once())->method('compare')->with('/media/.tmp/Movie.mkv', 2, 'ass', 3)
            ->willReturn(Result::commandFailure('The Before track, subtitle 3 of the video, could not be read.'));

        $body = (string) $this->controller(subjects: $subjects, outputCompare: $reader)
            ->subtitleTracks(self::trackCompare(['before' => '2', 'before_format' => 'ass', 'after' => '3', 'name' => 'Subtitle 4, Signs (Converted from ASS)']), PlaybackSource::StagedOutput)->getBody();

        self::assertStringContainsString('Subtitle 4, Signs (Converted from ASS)', $body);
        self::assertStringContainsString('The track it was made from', $body);
        self::assertStringContainsString('The Before track, subtitle 3 of the video, could not be read.', $body);

        $same = (string) $this->controller()->subtitleTracks(self::trackCompare(['before' => '3', 'before_format' => 'ass', 'after' => '3']), PlaybackSource::StagedOutput)->getBody();
        self::assertStringContainsString('These two tracks are not a subtitle track and the track it was made from.', $same);
    }

    /**
     * A track the run rewrote in its place is compared with the same track of the video the run
     * read, which `before_file` names, and the new track is read in the format the run wrote.
     */
    public function testARewrittenTrackIsComparedWithTheSameTrackOfTheVideoTheRunRead(): void
    {
        $subjects = $this->createMock(PlaybackSubjects::class);
        $subjects->expects($this->once())->method('resolve')->with(self::anything(), PlaybackSource::StagedOutput)
            ->willReturn(HlsSubject::stagedOutput(8, 0, '/media/.tmp/Movie.mkv', static fn(): ?float => null));
        $subjects->expects($this->once())->method('libraryFile')->with(940, self::anything())
            ->willReturn(HlsSubject::mediaFile(940, '/media/Movie.mkv', static fn(): ?float => null));
        $reader = $this->createMock(SubtitleOutputCompareReader::class);
        $reader->expects($this->once())->method('compare')->with('/media/.tmp/Movie.mkv', 2, 'ass', 2, 'ass', '/media/Movie.mkv')
            ->willReturn(Result::commandFailure('The Before track, subtitle 3 of the video, could not be read.'));

        $body = (string) $this->controller(subjects: $subjects, outputCompare: $reader)
            ->subtitleTracks(self::trackCompare(['before' => '2', 'before_format' => 'ass', 'after' => '2', 'after_format' => 'ass', 'before_file' => '940', 'name' => 'Subtitle 3, Signs']), PlaybackSource::StagedOutput)->getBody();

        self::assertStringContainsString('Subtitle 3, Signs', $body);
        self::assertStringContainsString('Before the run', $body);
        self::assertStringContainsString('The Before track, subtitle 3 of the video, could not be read.', $body);
    }

    /**
     * The request for the compare of two subtitle tracks of staged output 0 of staged row 8.
     *
     * @param array<string, mixed> $query
     */
    private static function trackCompare(array $query): Request
    {
        return (new Request('GET', '/partials/staged/8/outputs/0/subtitle-tracks/compare', $query))->withRouteParams(['id' => '8', 'index' => '0']);
    }

    /** The run and the path come from the request, and what the reader refuses is the dialog's text. */
    public function testTheNfoCompareAsksForTheRunsFileAndShowsARefusal(): void
    {
        $reader = $this->createMock(NfoCompareReader::class);
        $reader->expects($this->once())->method('read')->with(6, '/media/Show/tvshow.nfo')->willReturn(Result::invalidArgumentFailure('Only a dry run of Write NFO Files can be compared', LogLevel::Debug));

        $response = $this->controller(nfoCompare: $reader)->nfo((new Request('GET', '/partials/tasks/6/nfo-compare', ['path' => '/media/Show/tvshow.nfo']))->withRouteParams(['id' => '6']));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Only a dry run of Write NFO Files can be compared', (string) $response->getBody());
        self::assertStringContainsString('id="nfo-compare-modal"', (string) $response->getBody());
    }

    /** The run and the event come from the route, the text is escaped in its dialog, and a refusal is the dialog's text. */
    public function testAWrittenFileIsShownByItsRunAndEvent(): void
    {
        $reader = $this->createMock(\App\Web\Services\Files\WrittenFileReader::class);
        $reader->expects($this->exactly(2))->method('read')->with(6, 71)->willReturnOnConsecutiveCalls(
            Result::successWithArray(['name' => 'tvshow.nfo', 'text' => "<tvshow>\n  <title>Tom & Jerry</title>\n</tvshow>\n", 'writtenAt' => '2026-11-30 10:00:00', 'changedSince' => true]),
            Result::invalidArgumentFailure('The file is no longer where the run wrote it', LogLevel::Debug),
        );
        $request = (new Request('GET', '/partials/tasks/6/written/71'))->withRouteParams(['id' => '6', 'eventId' => '71']);
        $controller = $this->controller(writtenFiles: $reader);

        $shown = (string) $controller->written($request)->getBody();
        $refused = (string) $controller->written($request)->getBody();

        self::assertStringContainsString('id="written-file-modal"', $shown);
        self::assertStringContainsString('&lt;title&gt;Tom &amp; Jerry&lt;/title&gt;', $shown);
        self::assertStringContainsString('which changed after this run wrote it.', $shown);
        self::assertStringContainsString('The file is no longer where the run wrote it', $refused);
        self::assertStringNotContainsString('compare-text', $refused);
    }

    /**
     * The run recorded 10:00 UTC, which is 02:00 in Los Angeles, and the dialog says 02:00. The
     * page's date formatter reads a stored time as UTC, so a time that reached it already in the
     * settings' timezone was moved by the timezone's offset a second time.
     */
    public function testAWrittenFileSaysWhenItWasWrittenInTheSettingsTimezoneOnce(): void
    {
        $reader = self::createStub(\App\Web\Services\Files\WrittenFileReader::class);
        $reader->method('read')->willReturn(
            Result::successWithArray(['name' => 'tvshow.nfo', 'text' => '<tvshow/>', 'writtenAt' => '2026-11-30 10:00:00', 'changedSince' => false]),
        );
        $request = (new Request('GET', '/partials/tasks/6/written/71'))->withRouteParams(['id' => '6', 'eventId' => '71']);

        $shown = (string) $this->controller(writtenFiles: $reader, timezone: 'America/Los_Angeles')->written($request)->getBody();

        self::assertStringContainsString('Written by this run on 2026-11-30 02:00:00', $shown);
    }

    /**
     * @param Result<never>|null $historyRead The failure that every history read answers with, or null when each answers its rows.
     * @param string|null $timezone The settings' timezone, which the page's date formatter then has too, or null for UTC and a page without one.
     */
    private function controller(bool $snapshot = true, ?StagedOutput $staged = null, ?NfoCompareReader $nfoCompare = null, ?Result $historyRead = null, ?\App\Web\Services\Files\WrittenFileReader $writtenFiles = null, ?string $timezone = null, ?PlaybackSubjects $subjects = null, ?SubtitleOutputCompareReader $outputCompare = null, bool $partRenamed = false): FileCompareController
    {
        $dir = $this->createTemporaryDirectory('file-compare');
        mkdir($dir . '/library');
        mkdir($dir . '/trash');
        $this->live = $dir . '/library/Episode.en.srt';
        $this->copy = $dir . '/trash/Episode.en.ORIGINAL.srt';
        file_put_contents($this->live, "1\n00:00:01,000 --> 00:00:03,000\nI don't think so.\n");
        file_put_contents($this->copy, "1\n00:00:01,000 --> 00:00:03,000\nl don't think so.\n");
        $episode = $dir . '/library/Episode.mkv';
        $whole = $dir . '/library/Episodes.mkv';

        $logger = new SpyLogger();
        $config = self::createStub(Config::class);
        $views = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        if ($timezone !== null) {
            $config->method('settingString')->willReturnMap([['general.timezone', $timezone], ['general.date_format', DateFormatter::FORMAT_ISO]]);
            $views->setGlobal('dateFormatter', new DateFormatter(DateFormatter::FORMAT_ISO, $timezone));
        }
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findFileById')->willReturnMap(FileLookup::map([
            [1, new MediaFile(1, 42, 1, $this->live, 'Episode.en.srt', 'srt', 71, null, 0, '2026-11-03 14:02:00', DeleteReason::PROCESSED, '2026-11-01 10:00:00', trashedPath: $this->copy)],
            [2, new MediaFile(2, 42, 1, $this->live, 'Episode.en.srt', 'srt', 70, null, 0, null, null, '2026-11-03 14:02:00')],
            [11, new MediaFile(11, 43, 1, $episode, 'Episode.mkv', 'mkv', 1_555_395_017, null, 0, '2026-11-07 18:47:04', DeleteReason::PROCESSED, '2026-11-01 10:00:00')],
            [12, new MediaFile(12, 43, 1, $episode, 'Episode.mkv', 'mkv', 1_555_106_425, null, 0, null, null, '2026-11-07 18:47:04')],
            [21, new MediaFile(21, 44, 1, $whole, 'Episodes.mkv', 'mkv', 2_000, null, 0, '2026-11-01 09:15:00', DeleteReason::PROCESSED, '2026-11-01 09:12:00')],
            [22, new MediaFile(22, 44, 1, $dir . '/library/Part1.mkv', 'Part1.mkv', 'mkv', 1_000, null, 0, null, null, '2026-11-01 09:15:00')],
            [23, new MediaFile(23, 45, 1, $dir . '/library/Part2.mkv', 'Part2.mkv', 'mkv', 1_000, null, 0, $partRenamed ? '2026-11-02 09:15:00' : null, $partRenamed ? DeleteReason::RENAMED : null, '2026-11-01 09:15:00')],
            [24, new MediaFile(24, 45, 1, $dir . '/library/Part 2 - Pilot.mkv', 'Part 2 - Pilot.mkv', 'mkv', 1_000, null, 0, null, null, '2026-11-02 09:15:00')],
            [31, new MediaFile(31, 46, 1, $this->live, 'Episode.en.srt', 'srt', 71, null, 0, '2026-11-03 14:02:00', DeleteReason::PROCESSED, '2026-11-01 10:00:00', trashedPath: $this->copy)],
            [32, new MediaFile(32, 46, 1, $dir . '/library/Episode.en.srt', 'Episode.en.srt', 'srt', 70, null, 0, '2026-11-04 10:00:00', DeleteReason::RENAMED, '2026-11-03 14:02:00')],
            [34, new MediaFile(34, 46, 1, $this->live, 'Episode - Pilot.en.srt', 'srt', 70, null, 0, null, null, '2026-11-05 10:00:00')],
            [41, new MediaFile(41, 47, 1, $episode, 'Episode.mkv', 'mkv', 1_555_395_017, null, 0, '2026-11-07 18:47:04', DeleteReason::PROCESSED, '2026-11-01 10:00:00')],
            [42, new MediaFile(42, 47, 1, $episode, 'Episode.mkv', 'mkv', 1_555_106_425, null, 0, '2026-11-08 10:00:00', DeleteReason::RENAMED, '2026-11-07 18:47:04')],
            [43, new MediaFile(43, 47, 1, $episode, 'Episode - Pilot.mkv', 'mkv', 1_555_106_425, null, 0, null, null, '2026-11-08 10:00:00')],
        ]));
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listPathStrings')->willReturn(Result::successWithArray([$dir . '/library']));

        $payloads = [
            1 => [
                'selected_media_file_id' => 1, 'scope_path' => $this->live, 'media_item_id' => 42,
                'files' => [
                    ['id' => 2, 'deleted_at' => null, 'deleted_reason' => null, 'filename' => 'Episode.en.srt', 'file_extension' => 'srt', 'file_size' => 70, 'file_mtime' => '2026-11-03 14:02:00', 'created_at' => '2026-11-03 14:02:00', 'file_path' => $this->live],
                    ['id' => 1, 'deleted_at' => '2026-11-03 14:02:00', 'deleted_reason' => DeleteReason::PROCESSED, 'filename' => 'Episode.en.srt', 'file_extension' => 'srt', 'file_size' => 71, 'file_mtime' => '2026-11-01 10:00:00', 'created_at' => '2026-11-01 10:00:00', 'file_path' => $this->live, 'trashed_path' => $this->copy],
                ],
                'task_rows' => [
                    ['media_file_id' => 1, 'new_media_file_id' => 2, 'task_key' => TaskKeys::of(CleanSubtitleFiles::class), 'task_job_id' => 36912, 'result_status' => 'success', 'created_at' => '2026-11-03 14:02:00', 'task_file_history_id' => 9, 'task_job_status' => 'completed'],
                ],
            ],
            11 => [
                'selected_media_file_id' => 11, 'scope_path' => $episode, 'media_item_id' => 43,
                'files' => [
                    ['id' => 12, 'deleted_at' => null, 'deleted_reason' => null, 'filename' => 'Episode.mkv', 'file_extension' => 'mkv', 'file_size' => 1_555_106_425, 'file_mtime' => '2026-11-07 18:47:04', 'created_at' => '2026-11-07 18:47:04', 'file_path' => $episode],
                    ['id' => 11, 'deleted_at' => '2026-11-07 18:47:04', 'deleted_reason' => DeleteReason::PROCESSED, 'filename' => 'Episode.mkv', 'file_extension' => 'mkv', 'file_size' => 1_555_395_017, 'file_mtime' => '2026-11-01 10:00:00', 'created_at' => '2026-11-01 10:00:00', 'file_path' => $episode, 'trashed_path' => null, 'had_trash_copy' => true],
                ],
                'task_rows' => [
                    ['media_file_id' => 11, 'new_media_file_id' => 12, 'task_key' => TaskKeys::of(RemoveNonEnglishSubtitles::class), 'task_job_id' => 47828, 'result_status' => 'success', 'created_at' => '2026-11-07 18:47:04', 'task_file_history_id' => 10, 'task_job_status' => 'completed'],
                ],
            ],
            21 => [
                'selected_media_file_id' => 21, 'scope_path' => $whole, 'media_item_id' => 44,
                'files' => [
                    ['id' => 21, 'deleted_at' => '2026-11-01 09:15:00', 'deleted_reason' => DeleteReason::PROCESSED, 'filename' => 'Episodes.mkv', 'file_extension' => 'mkv', 'file_size' => 2_000, 'file_mtime' => '2026-11-01 09:12:00', 'created_at' => '2026-11-01 09:12:00', 'file_path' => $whole, 'trashed_path' => null, 'had_trash_copy' => true],
                ],
                'task_rows' => [
                    ['media_file_id' => 21, 'new_media_file_id' => 0, 'task_key' => TaskKeys::of(SplitMultiEpisodeFile::class), 'task_job_id' => 500, 'result_status' => 'success', 'created_at' => '2026-11-01 09:15:00', 'task_file_history_id' => 11, 'task_job_status' => 'completed'],
                ],
            ],
        ];
        $row = static fn(int $id, string $content, ?string $ended, ?string $reason, string $name, array $more = []): array => [
            'id' => $id, 'content' => $content, 'deleted_at' => $ended, 'deleted_reason' => $reason, 'filename' => $name, 'file_extension' => pathinfo($name, PATHINFO_EXTENSION), 'file_size' => 70,
            'file_mtime' => '2026-11-03 14:02:00', 'created_at' => '2026-11-03 14:02:00', 'file_path' => $dir . '/library/' . $name, ...$more,
        ];
        $payloads[31] = ['selected_media_file_id' => 31, 'media_item_id' => 46, 'files' => [
            $row(34, 'b', null, null, 'Episode - Pilot.en.srt'),
            $row(33, 'b', '2026-11-05 10:00:00', DeleteReason::RENAMED, 'Episode renamed once.en.srt'),
            $row(32, 'b', '2026-11-04 10:00:00', DeleteReason::RENAMED, 'Episode.en.srt'),
            $row(31, 'a', '2026-11-03 14:02:00', DeleteReason::PROCESSED, 'Episode.en.srt', ['trashed_path' => $this->copy]),
        ], 'task_rows' => [[...$payloads[1]['task_rows'][0], 'media_file_id' => 31, 'new_media_file_id' => 32]]] + $payloads[1];
        $payloads[41] = ['selected_media_file_id' => 41, 'media_item_id' => 47, 'files' => [
            $row(43, 'b', null, null, 'Episode - Pilot.mkv'),
            $row(42, 'b', '2026-11-08 10:00:00', DeleteReason::RENAMED, 'Episode.mkv'),
            $row(41, 'a', '2026-11-07 18:47:04', DeleteReason::PROCESSED, 'Episode.mkv', ['has_snapshot' => true]),
        ], 'task_rows' => [[...$payloads[11]['task_rows'][0], 'media_file_id' => 41, 'new_media_file_id' => 42]]] + $payloads[11];
        $payloads[23] = ['selected_media_file_id' => 23, 'media_item_id' => 45, 'files' => $partRenamed ? [
            $row(24, 'p', null, null, 'Part 2 - Pilot.mkv'),
            $row(23, 'p', '2026-11-02 09:15:00', DeleteReason::RENAMED, 'Part2.mkv'),
        ] : [$row(23, 'p', null, null, 'Part2.mkv')], 'task_rows' => []] + $payloads[21];
        $history = self::createStub(MediaTableService::class);
        $history->method('fetchFileHistory')->willReturnCallback(static fn(int $id): Result => $historyRead ?? Result::successWithArray($payloads[$id] ?? $payloads[1]));

        $reverter = self::createStub(TrackPropertyReverter::class);
        $reverter->method('check')->willReturn(TrackRevertCheck::none());
        $bytes = new ByteFormatter();
        $dates = new DateFormatterFactory($config, new AutomaticSettings());
        $trash = new TrashSourceResolver($logger, TrashLocationsFactory::forConfig($config));
        $presenter = new MediaHistoryPresenter(
            self::createStub(ViewRenderer::class),
            $bytes,
            new TaskRegistry(),
            $dates,
            $trash,
            FixedWritePolicy::readAndWrite(),
            $reverter,
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
        );

        $records = [12 => self::probe('removal'), 22 => self::probe('split-part1'), 23 => self::probe('split-part2'), 24 => self::probe('split-part2'), 43 => self::probe('removal')];
        $mediaInfo = self::createStub(MediaInfoRepository::class);
        $mediaInfo->method('findRecordByMediaFileId')->willReturnCallback(static fn(int $id): Result => Result::successWithNullableObject($records[$id] ?? null, MediaInfoRecord::class));
        $kept = self::snapshotOf(self::probe('episode'));
        $snapshots = self::createStub(MediaInfoHistory::class);
        $snapshots->method('find')->willReturnCallback(static fn(int $id): Result => Result::successWithNullableObject(
            $snapshot && in_array($id, [11, 21, 41], true) ? new MediaInfoSnapshot($id, '2026-11-07 18:47:04', $kept) : null,
            MediaInfoSnapshot::class,
        ));
        $snapshots->method('retentionDays')->willReturn(90);
        $taskFiles = self::createStub(TaskFileHistoryRepository::class);
        $taskFiles->method('outputMediaFileIds')->willReturnCallback(static fn(int $job, int $file): Result => Result::successWithArray($job === 500 && $file === 21 ? [22, 23] : []));
        $resultHandler = new ResultHandler($logger);
        $settings = new FixedSettingsConfig(['ui.mediainfo_friendly_labels' => true]);
        $languages = new LanguageUtils();
        $stagedOutputs = self::createStub(StagedOutputRepository::class);
        $stagedOutputs->method('find')->willReturn(Result::successWithNullableObject($staged, StagedOutput::class));

        return new FileCompareController(
            $history,
            $presenter,
            SubtitleCompareReaderFactory::real($this, $files, $libraries, $config),
            new MediaInfoVersionReader(
                $files,
                $mediaInfo,
                $snapshots,
                $trash,
                new MediaInfoJsonParser($logger, $languages, new MusicTagNormalizer()),
                self::createStub(CommandRunner::class),
                ToolPaths::offPath(),
                $resultHandler,
                \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            ),
            new MediaInfoComparePresenter(
                new CompareFieldCatalog($languages, $bytes),
                new StagedChangesPresenter($languages, $bytes, $settings, \Tests\Support\Files\ProbeGuardFactory::probesEverything()),
                $languages,
                $bytes,
                $settings,
            ),
            $snapshots,
            $taskFiles,
            $files,
            $stagedOutputs,
            new StagedOutputLocator($stagedOutputs, $resultHandler, \Tests\Support\Files\ProbeGuardFactory::probesEverything()),
            $bytes,
            $dates,
            $views,
            $resultHandler,
            $logger,
            $nfoCompare ?? self::createStub(NfoCompareReader::class),
            $writtenFiles ?? self::createStub(\App\Web\Services\Files\WrittenFileReader::class),
            $subjects ?? self::createStub(PlaybackSubjects::class),
            $outputCompare ?? self::createStub(SubtitleOutputCompareReader::class),
            new StagedChangesPresenter($languages, $bytes, $settings, \Tests\Support\Files\ProbeGuardFactory::probesEverything()),
        );
    }
}
