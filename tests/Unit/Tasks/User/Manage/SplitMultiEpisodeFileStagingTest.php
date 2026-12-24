<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Manage;

use App\Config\Cli\FinishedOutput;
use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Splitting\BlackScreenDetector;
use App\MediaProcessing\Splitting\MediaSplitter;
use App\MediaProcessing\Splitting\SplitSegmentNamer;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Staging\JoinedInstallUndo;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutputHolder;
use App\Tasks\Staging\StagedOutputInstaller;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use PHPUnit\Framework\TestCase;
use Tests\Support\BuildsASplitEpisodeResolver;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\OutputTempPaths;
use Tests\Support\Subtitles\PictureSubtitles;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

/**
 * A live split against a scripted ffmpeg, with Finished Output set to Always Wait and to Install.
 *
 * Off, the parts wait in `.tmp/` and the outcome lists them with the original's archive, so
 * the original stays in the library until Accept. On, the same parts are installed at once
 * and the original archived, through the installer Accept uses.
 *
 * Split Evenly When No Break Is Found is on in most cases, so the cut falls on the exact half
 * when the scripted FFmpeg finds no break, and the parts follow Finished Output. With it off, a
 * file in which no break is found is not split. A cut at a chapter mark, at a weaker sign, or at
 * a black screen far from where it was expected follows Finished Output like any other cut, and
 * its report says why.
 */
final class SplitMultiEpisodeFileStagingTest extends TestCase
{
    use BuildsASplitEpisodeResolver;
    use CreatesTemporaryDirectories;
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;

    /** What the report says of the black screen at 19:21, which is 3:39 before the cut expected at 23:00. */
    private const string FAR_CUT_NOTE = 'Cut at 19:21, at a black screen 3:39 before the expected 23:00.';

    private const string EVEN_NOTE = 'Cut at 22:30, at half of the file\'s length.';

    private const string FAINT_NOTE = 'Cut at 21:50, at a nearly black screen.';

    /**
     * What FFmpeg prints for a file with sound whose window holds a nearly black screen at 21:50
     * during a silence, at times from the window's start at 18:30.
     */
    private const string FAINT_IN_A_SILENCE = "  Stream #0:1: Audio: aac (LC), 48000 Hz, stereo\nsilence_start: 199.9\nblack_start:200 black_end:200.4 black_duration:0.4\nsilence_end: 200.5 | silence_duration: 0.6";

    /** What the search for nearly black screens and scene changes reads, at times from the window's start at 18:30. */
    private string $faint = '';

    /**
     * What the report says of the second part, because the stand-in ffprobe reads no keyframe within
     * 15 seconds of any cut and writes no segment list, so how far the part starts is not known.
     */
    private const string NO_KEYFRAME_NEAR = 'Part 2 starts on the first keyframe after its cut, because no keyframe lies within 15 seconds of the cut.';

    private string $season;
    private string $source;

    /** How many times the segment muxer ran, which is how many times the file was cut. */
    private int $segmentRuns = 0;

    /**
     * Where the segment muxer says each part starts and ends, as the segment list beside the parts
     * names them, or empty to write no list, so each part takes its cut time.
     *
     * @var list<array{float, float}>
     */
    private array $listedParts = [];

    /** What another program does to the original while the segment muxer runs. */
    private ?\Closure $meanwhile = null;

    /** How many segments FFmpeg does not write, as for a file that ends before the last cut. */
    private int $partsLeftOut = 0;

    /** What gives the original's subtitle files and other sidecars their rows, when a test watches it. */
    private ?\App\MediaProcessing\Splitting\SplitSidecarRows $subtitleRows = null;

    /** The plan registry the task reads a person's cuts from, or null for a run with no plan. */
    private ?\App\Tasks\Plans\TaskPlanRegistry $plans = null;

    /** The Finished Output the run takes, in place of the one the first argument of split() names. */
    private ?FinishedOutput $finishedOutput = null;

    /**
     * The result of the last processItem(), which a test that expects any result reads.
     *
     * @var Result<mixed>|null
     */
    private ?Result $lastResult = null;

    protected function setUp(): void
    {
        $this->season = $this->createTemporaryDirectory('split-staging') . '/Season 01';
        mkdir($this->season . '/.tmp', 0777, true);
        $this->source = $this->season . '/Show S01E01-E02 Both Titles.mkv';
        file_put_contents($this->source, 'original');
    }

    public function testWithAutoAcceptOffThePartsWaitAndTheOriginalStays(): void
    {
        $installer = $this->createMock(StagedOutputInstaller::class);
        $installer->expects($this->never())->method('install');

        $outcome = $this->split(autoAccept: false, installer: $installer);

        self::assertTrue($outcome->isStaged());
        self::assertFalse($outcome->changed, 'nothing was installed');
        self::assertSame([], $outcome->outputs);
        self::assertSame('original', file_get_contents($this->source));

        $roles = array_map(static fn(StagedFile $file): StagedFileRole => $file->role, $outcome->stagedFiles);
        self::assertSame([StagedFileRole::Part, StagedFileRole::Part, StagedFileRole::Archive], $roles);
        [$first, $second, $archive] = $outcome->stagedFiles;
        self::assertSame('segment 0', file_get_contents($first->tempPath));
        self::assertSame('segment 1', file_get_contents($second->tempPath));
        self::assertFileDoesNotExist($first->finalPath);
        self::assertSame([0.0, 1350.0], [$first->startSeconds, $first->lengthSeconds]);
        self::assertSame([1350.0, 1350.0], [$second->startSeconds, $second->lengthSeconds]);
        self::assertSame(OutputKind::AddIndependent, $first->kind);
        self::assertSame($this->source, $archive->tempPath, 'the archive entry names the original where it is');
        self::assertSame(
            \App\Core\Utils\PathNormalizer::normalize($this->season) . '/.trash/SplitMultiEpisodeFile/' . basename($this->source) . '.trashed',
            $archive->finalPath,
        );
        self::assertSame(OutputKind::Trash, $archive->kind);

        self::assertSame(NameMark::fromStars('Split into 2 parts, waiting in *Staged Files*'), $outcome->report?->summary);
    }

    public function testWithAutoAcceptOnThePartsAreInstalledAndTheOriginalArchived(): void
    {
        $logger = FileTransferFactory::silentLogger();
        $installer = new StagedOutputInstaller(
            $this->guardedTransfer(dirname($this->season), FileTransferFactory::sameDevice()),
            OutputTempPaths::alwaysReturning('/unused'),
            new ResultHandler($logger),
            $logger,
            self::createStub(FileInstaller::class),
            FixedLongNameConfig::policy(),
            self::createStub(JoinedInstallUndo::class),
        );

        $outcome = $this->split(autoAccept: true, installer: $installer);

        self::assertFalse($outcome->isStaged());
        self::assertTrue($outcome->changed);
        $declared = array_map(static fn(OutputFile $output): OutputKind => $output->kind, $outcome->outputs);
        self::assertSame([OutputKind::AddIndependent, OutputKind::AddIndependent, OutputKind::Trash], array_values($declared));
        self::assertFileDoesNotExist($this->source);
        self::assertSame('original', file_get_contents($outcome->outputs[2]->path));
        self::assertSame('segment 0', file_get_contents($outcome->outputs[0]->path));
        self::assertSame($this->season, dirname($outcome->outputs[0]->path));
    }

    /**
     * A split installed at once keeps what its install could not finish in the row, such as a
     * subtitle of the original that the trash would not take and that stays beside the parts, as
     * a join's row does. Before, the row said only "Split into 2 parts".
     */
    public function testAFileTheInstallLeftInTheFolderIsNamedInTheRow(): void
    {
        $installer = $this->createMock(StagedOutputInstaller::class);
        $installer->expects($this->once())->method('install')->willReturn(Result::successWithObject(
            ProcessOutcome::changed()->withReport(FileReport::summary('Installed')->withDetail(FileReportDetail::text('Not moved to the trash: Show S01E01-E02.en.srt'))),
        ));

        $outcome = $this->split(autoAccept: true, installer: $installer);

        self::assertSame('Split into 2 parts', $outcome->report?->summary);
        self::assertContains('Not moved to the trash: Show S01E01-E02.en.srt', array_map(static fn(FileReportDetail $detail): string => $detail->text, $outcome->report->details));
    }

    /**
     * The subtitle beside the original is cut at the same point as the video, so each part gets
     * the cues of its own stretch from its own start, named after the part, and the original
     * subtitle goes to the trash with the original video. The cut falls on the exact half, 22:30.
     */
    public function testEachPartGetsItsOwnStretchOfTheSubtitle(): void
    {
        $subtitle = $this->season . '/Show S01E01-E02 Both Titles.en.srt';
        file_put_contents($subtitle, "1\n00:00:10,000 --> 00:00:12,000\nOne.\n\n2\n00:23:00,000 --> 00:23:02,000\nTwo.\n");

        $outcome = $this->split(autoAccept: false, installer: self::createStub(StagedOutputInstaller::class));

        $roles = array_map(static fn(StagedFile $file): StagedFileRole => $file->role, $outcome->stagedFiles);
        self::assertSame([StagedFileRole::Part, StagedFileRole::Part, StagedFileRole::PartSidecar, StagedFileRole::PartSidecar, StagedFileRole::Archive, StagedFileRole::Archive], $roles);
        [$first, $second, $firstSubtitle, $secondSubtitle, , $subtitleArchive] = $outcome->stagedFiles;
        self::assertSame("1\n00:00:10,000 --> 00:00:12,000\nOne.\n\n", file_get_contents($firstSubtitle->tempPath));
        self::assertSame("1\n00:00:30,000 --> 00:00:32,000\nTwo.\n", file_get_contents($secondSubtitle->tempPath));
        self::assertSame(self::stemOf($first->finalPath) . '.en.srt', $firstSubtitle->finalPath);
        self::assertSame(self::stemOf($second->finalPath) . '.en.srt', $secondSubtitle->finalPath);
        self::assertSame([OutputKind::AddIndependent, $subtitle], [$firstSubtitle->kind, $firstSubtitle->fromPath]);
        self::assertSame([$subtitle, OutputKind::TrashConsumed], [$subtitleArchive->tempPath, $subtitleArchive->kind]);
        self::assertStringEndsWith('/.trash/SplitMultiEpisodeFile/' . basename($subtitle) . '.trashed', $subtitleArchive->finalPath);
        self::assertSame(filesize($subtitle), $subtitleArchive->sourceSize, 'Accept refuses a subtitle that changed since the cut');
        self::assertNull($outcome->reviewReason, 'a subtitle that was cut asks for no look');
        self::assertSame('Subtitles', $outcome->report?->details[1]->label);
    }

    /**
     * A VobSub pair and a PGS file hold pictures, and each part gets the pictures of its own
     * stretch: a new index and `.sub` file, and a new `.sup` file, with the times moved to the
     * part's start. Nothing is lost, so the split asks for no look.
     */
    public function testEachPartGetsThePicturesOfItsStretch(): void
    {
        $stem = $this->season . '/Show S01E01-E02 Both Titles';
        file_put_contents($stem . '.en.idx', "id: en, index: 0\ntimestamp: 00:00:10:000, filepos: 000000000\ntimestamp: 00:23:00:000, filepos: 000000800\n");
        file_put_contents($stem . '.en.sub', PictureSubtitles::vobSubPicture(0x20, 2_000) . PictureSubtitles::vobSubPicture(0x20, 2_000));
        file_put_contents($stem . '.en.sup', PictureSubtitles::pgsSet(10_000, PictureSubtitles::EPOCH_START, 1) . PictureSubtitles::pgsSet(12_000, PictureSubtitles::NORMAL, 0)
            . PictureSubtitles::pgsSet(1_380_000, PictureSubtitles::EPOCH_START, 1) . PictureSubtitles::pgsSet(1_382_000, PictureSubtitles::NORMAL, 0));
        $outcome = $this->split(autoAccept: false, installer: self::createStub(StagedOutputInstaller::class));

        self::assertNull($outcome->reviewReason, 'every picture subtitle was cut');
        $parts = [];
        foreach ($outcome->stagedFiles as $file) {
            if ($file->role === StagedFileRole::PartSidecar) {
                $parts[basename($file->finalPath)] = $file;
            }
        }
        [$first, $second] = array_values(array_filter($outcome->stagedFiles, static fn(StagedFile $file): bool => $file->role === StagedFileRole::Part));
        $one = basename(self::stemOf($first->finalPath));
        $two = basename(self::stemOf($second->finalPath));
        ksort($parts);
        self::assertSame([$one . '.en.idx', $one . '.en.sub', $one . '.en.sup', $two . '.en.idx', $two . '.en.sub', $two . '.en.sup'], array_keys($parts));
        self::assertSame("id: en, index: 0\ntimestamp: 00:00:10:000, filepos: 000000000\n", file_get_contents($parts[$one . '.en.idx']->tempPath));
        self::assertSame("id: en, index: 0\ntimestamp: 00:00:30:000, filepos: 000000000\n", file_get_contents($parts[$two . '.en.idx']->tempPath));
        self::assertSame(PictureSubtitles::vobSubPicture(0x20, 2_000), file_get_contents($parts[$two . '.en.sub']->tempPath));
        self::assertSame(PictureSubtitles::pgsSet(30_000, PictureSubtitles::EPOCH_START, 1) . PictureSubtitles::pgsSet(32_000, PictureSubtitles::NORMAL, 0), file_get_contents($parts[$two . '.en.sup']->tempPath));
        self::assertSame([$stem . '.en.idx', $stem . '.en.sub', $stem . '.en.sup'], [$parts[$two . '.en.idx']->fromPath, $parts[$two . '.en.sub']->fromPath, $parts[$two . '.en.sup']->fromPath]);
        $archives = array_values(array_filter($outcome->stagedFiles, static fn(StagedFile $file): bool => $file->kind === OutputKind::TrashConsumed));
        self::assertCount(3, $archives);
    }

    /**
     * A MicroDVD file counts frames, which Tabularr cannot turn into times, so it goes to the
     * trash with the original whole and no part gets it. That loses the subtitle for the parts,
     * so the split waits for a look whatever Finished Output says.
     */
    public function testASubtitleOfAFormatWithNoTimesGoesToTheTrashWholeAndTheSplitWaits(): void
    {
        file_put_contents($this->season . '/Show S01E01-E02 Both Titles.sub', '{100}{200}Frames only.');
        $installer = $this->createMock(StagedOutputInstaller::class);
        $installer->expects($this->never())->method('install');

        $outcome = $this->split(autoAccept: true, installer: $installer);

        self::assertTrue($outcome->isStaged());
        self::assertSame(
            'The subtitle file Show S01E01-E02 Both Titles.sub cannot be cut at the parts, because it is not in a format whose times Tabularr can move, so it goes to the trash with the original and no part gets it.',
            $outcome->reviewReason,
        );
    }

    /**
     * A subtitle in the video's own folder of a `Subs` folder is cut into the same folder of each
     * part, and one directly in `Subs`, or one beside the video whose name does not start with the
     * video's, belongs to the video when the folder holds no other video, so it is cut too.
     */
    public function testTheSubtitlesOfASubsFolderAndOfOtherNamesAreCutWhenTheyAreTheVideos(): void
    {
        $text = "1\n00:00:10,000 --> 00:00:12,000\nOne.\n\n2\n00:23:00,000 --> 00:23:02,000\nTwo.\n";
        mkdir($this->season . '/Subs/Show S01E01-E02 Both Titles', 0777, true);
        file_put_contents($this->season . '/Subs/Show S01E01-E02 Both Titles/2_English.srt', $text);
        file_put_contents($this->season . '/Subs/3_French.srt', $text);
        file_put_contents($this->season . '/English.srt', $text);
        $outcome = $this->split(autoAccept: false, installer: self::createStub(StagedOutputInstaller::class));

        self::assertNull($outcome->reviewReason);
        [$first, $second] = array_values(array_filter($outcome->stagedFiles, static fn(StagedFile $file): bool => $file->role === StagedFileRole::Part));
        $finals = [];
        foreach ($outcome->stagedFiles as $file) {
            if ($file->role === StagedFileRole::PartSidecar) {
                $finals[substr($file->finalPath, strlen($this->season) + 1)] = (string) file_get_contents($file->tempPath);
            }
        }
        $one = basename(self::stemOf($first->finalPath));
        $two = basename(self::stemOf($second->finalPath));
        ksort($finals);
        $expected = [
            'Subs/' . $one . '/2_English.srt' => "1\n00:00:10,000 --> 00:00:12,000\nOne.\n\n",
            'Subs/' . $one . '/3_French.srt' => "1\n00:00:10,000 --> 00:00:12,000\nOne.\n\n",
            'Subs/' . $two . '/2_English.srt' => "1\n00:00:30,000 --> 00:00:32,000\nTwo.\n",
            'Subs/' . $two . '/3_French.srt' => "1\n00:00:30,000 --> 00:00:32,000\nTwo.\n",
            $one . '.English.srt' => "1\n00:00:10,000 --> 00:00:12,000\nOne.\n\n",
            $two . '.English.srt' => "1\n00:00:30,000 --> 00:00:32,000\nTwo.\n",
        ];
        ksort($expected);
        self::assertSame($expected, $finals);
        $archives = array_map(static fn(StagedFile $file): string => $file->tempPath, array_values(array_filter($outcome->stagedFiles, static fn(StagedFile $file): bool => $file->kind === OutputKind::TrashConsumed)));
        self::assertEqualsCanonicalizing([
            $this->season . '/Subs/Show S01E01-E02 Both Titles/2_English.srt',
            $this->season . '/Subs/3_French.srt',
            $this->season . '/English.srt',
        ], $archives);
    }

    /** A folder of several videos says nothing about which one a subtitle of another name is for, so it stays. */
    public function testASubtitleOfAnotherNameInAFolderOfSeveralVideosStays(): void
    {
        file_put_contents($this->season . '/Show S01E03.mkv', 'another episode');
        file_put_contents($this->season . '/English.srt', "1\n00:00:10,000 --> 00:00:12,000\nOne.\n");
        mkdir($this->season . '/Subs');
        file_put_contents($this->season . '/Subs/English.srt', "1\n00:00:10,000 --> 00:00:12,000\nOne.\n");

        $outcome = $this->split(autoAccept: false, installer: self::createStub(StagedOutputInstaller::class));

        self::assertSame([], array_values(array_filter($outcome->stagedFiles, static fn(StagedFile $file): bool => $file->role === StagedFileRole::PartSidecar || $file->kind === OutputKind::TrashConsumed)));
    }

    /**
     * A subtitle file Tabularr holds no row of, such as one downloaded since the last scan, gets
     * its row before the split cuts it, so the split's event can name it and a Restore of the
     * original brings it back.
     */
    public function testTheSubtitlesBesideTheOriginalGetTheirRowsBeforeTheCut(): void
    {
        $subtitle = $this->season . '/Show S01E01-E02 Both Titles.en.srt';
        file_put_contents($subtitle, "1\n00:00:10,000 --> 00:00:12,000\nOne.\n\n2\n00:23:00,000 --> 00:23:02,000\nTwo.\n");
        $this->subtitleRows = $this->createMock(\App\MediaProcessing\Splitting\SplitSidecarRows::class);
        $tracked = [];
        $this->subtitleRows->expects($this->once())->method('track')->willReturnCallback(function (array $paths) use (&$tracked): void {
            self::assertSame(0, $this->segmentRuns, 'the rows are written before the video is cut');
            $tracked = $paths;
        });

        $this->split(autoAccept: false, installer: self::createStub(StagedOutputInstaller::class));

        self::assertSame(1, $this->segmentRuns);
        self::assertSame([$subtitle], $tracked);
    }

    /**
     * A file named after the original that is no subtitle, such as its NFO file and its
     * thumbnail, describes the original alone, so it goes to the trash with it rather than stay
     * beside no video, and a Restore of the original brings it back. It is moved as it is, so it
     * carries no stamp, and Accept does not refuse it when a media manager rewrote it meanwhile.
     * The task monitor names it, and it asks for no look.
     */
    public function testTheOriginalsOtherSidecarsGoToTheTrashWithIt(): void
    {
        $nfo = $this->season . '/Show S01E01-E02 Both Titles.nfo';
        $thumb = $this->season . '/Show S01E01-E02 Both Titles-thumb.jpg';
        file_put_contents($nfo, '<episodedetails/>');
        file_put_contents($thumb, 'jpeg');
        $this->subtitleRows = $this->createMock(\App\MediaProcessing\Splitting\SplitSidecarRows::class);
        $this->subtitleRows->expects($this->once())->method('track')->with([$thumb, $nfo]);

        $outcome = $this->split(autoAccept: false, installer: self::createStub(StagedOutputInstaller::class));

        $archives = array_values(array_filter($outcome->stagedFiles, static fn(StagedFile $file): bool => $file->kind === OutputKind::TrashConsumed));
        self::assertSame([$thumb, $nfo], array_map(static fn(StagedFile $file): string => $file->tempPath, $archives));
        self::assertSame([StagedFileRole::Archive, StagedFileRole::Archive], array_map(static fn(StagedFile $file): StagedFileRole => $file->role, $archives));
        self::assertStringEndsWith('/.trash/SplitMultiEpisodeFile/' . basename($nfo) . '.trashed', $archives[1]->finalPath);
        self::assertNull($archives[1]->sourceStamp(), 'a sidecar a media manager rewrote is moved as it is');
        self::assertNull($outcome->reviewReason);
        $detail = $outcome->report?->details[1];
        self::assertSame('Files that go to the trash with the original', $detail?->label);
        self::assertSame(\App\Tasks\Batch\Results\FileReportTagTone::Removed, $detail->tone);
        self::assertSame([basename($thumb), basename($nfo)], array_column($detail->items, 'text'));
    }

    /** Installed at once, a part's subtitle names the subtitle it was cut from, which goes to the trash by its own path. */
    public function testInstalledPartSubtitlesNameTheSubtitleTheyWereCutFrom(): void
    {
        $subtitle = $this->season . '/Show S01E01-E02 Both Titles.en.srt';
        file_put_contents($subtitle, "1\n00:00:10,000 --> 00:00:12,000\nOne.\n\n2\n00:23:00,000 --> 00:23:02,000\nTwo.\n");
        $logger = FileTransferFactory::silentLogger();
        $installer = new StagedOutputInstaller(
            $this->guardedTransfer(dirname($this->season), FileTransferFactory::sameDevice()),
            OutputTempPaths::alwaysReturning('/unused'),
            new ResultHandler($logger),
            $logger,
            self::createStub(FileInstaller::class),
            FixedLongNameConfig::policy(),
            self::createStub(JoinedInstallUndo::class),
        );

        $outcome = $this->split(autoAccept: true, installer: $installer);

        $declared = array_map(static fn(OutputFile $output): array => [$output->kind, $output->fromPath], $outcome->outputs);
        self::assertSame([
            [OutputKind::AddIndependent, null],
            [OutputKind::AddIndependent, null],
            [OutputKind::AddIndependent, $subtitle],
            [OutputKind::AddIndependent, $subtitle],
            [OutputKind::Trash, null],
            [OutputKind::TrashConsumed, null],
        ], $declared);
        self::assertFileDoesNotExist($subtitle);
        self::assertSame($subtitle, $outcome->outputs[5]->path, 'the consumed subtitle is found by the path it left');
        self::assertIsString($outcome->outputs[5]->trashPath);
        self::assertFileExists($outcome->outputs[5]->trashPath);
        self::assertSame("1\n00:00:30,000 --> 00:00:32,000\nTwo.\n", file_get_contents($outcome->outputs[3]->path));
    }

    private static function stemOf(string $path): string
    {
        return dirname($path) . '/' . pathinfo($path, PATHINFO_FILENAME);
    }

    /**
     * With Split Evenly When No Break Is Found off, a file in which no break is found stays as it
     * is: nothing is cut, nothing is staged, and the row says how to cut it.
     */
    public function testAFileWithNoBreakIsLeftWholeWithTheOptionOff(): void
    {
        $installer = $this->createMock(StagedOutputInstaller::class);
        $installer->expects($this->never())->method('install');

        $outcome = $this->split(autoAccept: true, installer: $installer, splitEvenly: false);

        self::assertSame(0, $this->segmentRuns, 'the file is never cut');
        self::assertTrue($outcome->isSkipped());
        self::assertFalse($outcome->isStaged());
        self::assertSame('No break between the episodes was found near 22:30, so the file is not split', $outcome->report?->summary);
        self::assertSame(NameMark::fromStars('Set the cut yourself with *Choose Where to Cut*, or run the task again with *Split Evenly When No Break Is Found* on to split the file in half.'), $outcome->report->details[0]->text);
        self::assertSame('original', file_get_contents($this->source));
    }

    /**
     * With Split Evenly When No Break Is Found on, the cut falls on the exact half and the parts
     * follow Finished Output: with Install they are installed with no look, and the report says
     * where the cut is, why, and what to play to check it.
     */
    public function testAnEvenSplitIsInstalledWithAutoAcceptOnWhenTheOptionIsOn(): void
    {
        $installer = $this->createMock(StagedOutputInstaller::class);
        $installer->expects($this->once())->method('install')->willReturn(Result::successWithObject(ProcessOutcome::changed()));

        $outcome = $this->split(autoAccept: true, installer: $installer, splitEvenly: true);

        self::assertFalse($outcome->isStaged());
        self::assertNull($outcome->reviewReason);
        self::assertSame('Split into 2 parts', $outcome->report?->summary);
        self::assertSame(self::EVEN_NOTE . ' ' . self::NO_KEYFRAME_NEAR, $outcome->report->details[1]->text);
    }

    /** With Finished Output set to Always Wait, an even split waits in Staged Files like any split, with no look asked for. */
    public function testAnEvenSplitWaitsWithAutoAcceptOffAndAsksForNoLook(): void
    {
        $outcome = $this->split(autoAccept: false, installer: self::createStub(StagedOutputInstaller::class), splitEvenly: true);

        self::assertTrue($outcome->isStaged());
        self::assertNull($outcome->reviewReason);
        self::assertSame(1350.0, $outcome->stagedFiles[1]->startSeconds, 'the cut falls on the exact half');
        self::assertSame(self::EVEN_NOTE . ' ' . self::NO_KEYFRAME_NEAR, $outcome->report?->details[1]->text);
    }

    /** A nearly black screen is a break, so the file is cut there with the option off, and at Install the parts go into the library. */
    public function testACutAtANearlyBlackScreenIsInstalledAtInstall(): void
    {
        $this->faint = self::FAINT_IN_A_SILENCE;
        $installer = $this->createMock(StagedOutputInstaller::class);
        $installer->expects($this->once())->method('install')->willReturn(Result::successWithObject(ProcessOutcome::changed()));

        $outcome = $this->split(autoAccept: true, installer: $installer, splitEvenly: false);

        self::assertFalse($outcome->isStaged());
        self::assertSame(self::FAINT_NOTE . ' ' . self::NO_KEYFRAME_NEAR, $outcome->report?->details[1]->text);
    }

    /**
     * A nearly black screen heard over sound is no break, so a file with nothing else near its cut
     * is left whole, and its row says why the screen that Choose Where to Cut shows was not taken.
     */
    public function testANearlyBlackScreenOverSoundLeavesTheFileWholeAndItsRowSaysWhy(): void
    {
        $this->faint = "  Stream #0:1: Audio: aac (LC), 48000 Hz, stereo\nblack_start:200 black_end:200.4 black_duration:0.4";

        $outcome = $this->split(autoAccept: true, installer: self::createStub(StagedOutputInstaller::class), splitEvenly: false);

        self::assertSame(0, $this->segmentRuns, 'the file is never cut');
        self::assertTrue($outcome->isSkipped());
        self::assertSame('No break between the episodes was found near 22:30, so the file is not split', $outcome->report?->summary);
        self::assertSame(
            [
                'The nearly black screen at 21:50 is not taken as a break, because the sound goes on through it.',
                NameMark::fromStars('Set the cut yourself with *Choose Where to Cut*, or run the task again with *Split Evenly When No Break Is Found* on to split the file in half.'),
            ],
            array_map(static fn($detail) => $detail->text, $outcome->report->details),
        );
        self::assertSame([[1310.0, 1310.4]], $outcome->report->adjustment['faint'] ?? null, 'Choose Where to Cut still shows it');
    }

    /** Split evenly, the file is cut at its half, and its row says only where it was cut and at what. */
    public function testANearlyBlackScreenOverSoundIsNotNamedOnASplitRow(): void
    {
        $this->faint = "  Stream #0:1: Audio: aac (LC), 48000 Hz, stereo\nblack_start:200 black_end:200.4 black_duration:0.4";

        $outcome = $this->split(autoAccept: false, installer: self::createStub(StagedOutputInstaller::class), splitEvenly: true);

        self::assertTrue($outcome->isStaged());
        self::assertSame([self::EVEN_NOTE . ' ' . self::NO_KEYFRAME_NEAR], array_map(static fn($detail) => $detail->text, array_slice($outcome->report->details ?? [], 1)));
    }

    /** At Always Wait the parts wait, the row says where the file was cut and at what, and Adjust Cuts opens on the cut. */
    public function testACutAtANearlyBlackScreenWaitsAtAlwaysWait(): void
    {
        $this->faint = self::FAINT_IN_A_SILENCE;

        $outcome = $this->split(autoAccept: false, installer: self::createStub(StagedOutputInstaller::class), splitEvenly: false);

        self::assertTrue($outcome->isStaged());
        self::assertNull($outcome->reviewReason);
        self::assertSame([self::FAINT_NOTE . ' ' . self::NO_KEYFRAME_NEAR], array_map(static fn($detail) => $detail->text, array_slice($outcome->report->details ?? [], 1)));
        self::assertSame([1310.0], $outcome->report?->adjustment['cuts'] ?? null, 'the dialog opens on the cut the parts have');
        self::assertSame([[1310.0, 1310.4]], $outcome->report->adjustment['faint'] ?? null);
    }

    /** At Wait When Unsure the parts wait too, and the row says why the cut is unsure. */
    public function testWaitWhenUnsureKeepsACutAtANearlyBlackScreenInStagedFiles(): void
    {
        $this->faint = self::FAINT_IN_A_SILENCE;
        $this->finishedOutput = FinishedOutput::WaitWhenUnsure;

        $outcome = $this->split(autoAccept: true, installer: self::createStub(StagedOutputInstaller::class), splitEvenly: false);

        self::assertTrue($outcome->isStaged());
        self::assertSame(NameMark::fromStars('*Finished Output* is *Wait When Unsure*, and the cut at 21:50 can be in a dark scene, so the parts wait in *Staged Files*.'), $outcome->reviewReason);
    }

    /**
     * The window runs 270 seconds either side of 23:00, where the cut is expected once the
     * next episode's credits are allowed for. A black screen at 19:21 is inside it but more
     * than half of it away, so the cut is made there and the parts follow Finished Output:
     * on, they are installed with no look, and the report says why the cut is where it is.
     */
    public function testABlackScreenFarFromTheExpectedCutIsInstalledWithAutoAcceptOn(): void
    {
        $installer = $this->createMock(StagedOutputInstaller::class);
        $installer->expects($this->once())->method('install')->willReturn(Result::successWithObject(ProcessOutcome::changed()));

        $outcome = $this->split(autoAccept: true, installer: $installer, splitEvenly: false, black: 'black_start:50 black_end:52 black_duration:2');

        self::assertFalse($outcome->isStaged());
        self::assertNull($outcome->reviewReason);
        self::assertSame(self::FAR_CUT_NOTE . ' ' . self::NO_KEYFRAME_NEAR, $outcome->report?->details[1]->text, 'the task monitor says why the cut is where it is');
    }

    /** With Finished Output set to Always Wait, a far cut waits in Staged Files like any split, with no look asked for and the same note. */
    public function testABlackScreenFarFromTheExpectedCutWaitsWithAutoAcceptOffAndAsksForNoLook(): void
    {
        $outcome = $this->split(autoAccept: false, installer: self::createStub(StagedOutputInstaller::class), splitEvenly: false, black: 'black_start:50 black_end:52 black_duration:2');

        self::assertTrue($outcome->isStaged());
        self::assertNull($outcome->reviewReason);
        self::assertSame(self::FAR_CUT_NOTE . ' ' . self::NO_KEYFRAME_NEAR, $outcome->report?->details[1]->text);
    }

    /**
     * With no black screen, the chapter mark nearest the expected cut at 23:00 inside its
     * window takes the cut. The marks at 15:00 and 33:20 are outside the window. The parts
     * follow Finished Output, so on they are installed, and the task monitor's report says
     * the cut came from a chapter.
     */
    public function testACutWithNoBlackScreenTakesTheNearestChapterMarkAndIsInstalledWithAutoAcceptOn(): void
    {
        $installer = $this->createMock(StagedOutputInstaller::class);
        $installer->expects($this->once())->method('install')->willReturn(Result::successWithObject(ProcessOutcome::changed()));

        $outcome = $this->split(autoAccept: true, installer: $installer, splitEvenly: false, chapters: [0.0, 900.0, 1365.5, 1530.0, 2000.0]);

        self::assertFalse($outcome->isStaged());
        self::assertNull($outcome->reviewReason);
        self::assertSame('Cut at 22:45, at a chapter mark.' . ' ' . self::NO_KEYFRAME_NEAR, $outcome->report?->details[1]->text);
    }

    /** With Finished Output set to Always Wait, a chapter cut waits in Staged Files with no look asked for and the same note. */
    public function testAChapterCutWaitsWithAutoAcceptOffAndAsksForNoLook(): void
    {
        $outcome = $this->split(autoAccept: false, installer: self::createStub(StagedOutputInstaller::class), splitEvenly: false, chapters: [0.0, 900.0, 1365.5, 1530.0, 2000.0]);

        self::assertTrue($outcome->isStaged());
        self::assertNull($outcome->reviewReason);
        self::assertSame(1365.0, $outcome->stagedFiles[1]->startSeconds, 'FFmpeg is asked to cut at the chapter mark, rounded down to a second');
        self::assertSame('Cut at 22:45, at a chapter mark.' . ' ' . self::NO_KEYFRAME_NEAR, $outcome->report?->details[1]->text);
    }

    /**
     * Wait When Unsure keeps the parts of a split whose black screen lies more than half the
     * search window from where the cut was expected, and the row says why in one sentence.
     */
    public function testWaitWhenUnsureKeepsAFarCutInStagedFiles(): void
    {
        $this->finishedOutput = FinishedOutput::WaitWhenUnsure;
        $installer = $this->createMock(StagedOutputInstaller::class);
        $installer->expects($this->never())->method('install');

        $outcome = $this->split(autoAccept: true, installer: $installer, splitEvenly: false, black: 'black_start:50 black_end:52 black_duration:2');

        self::assertTrue($outcome->isStaged());
        self::assertSame(NameMark::fromStars('*Finished Output* is *Wait When Unsure*, and the cut at 19:21 lies 3:39 before the expected 23:00, so the parts wait in *Staged Files*.'), $outcome->reviewReason);
    }

    /** Wait When Unsure keeps the parts of a file that was split evenly. */
    public function testWaitWhenUnsureKeepsAnEvenSplitInStagedFiles(): void
    {
        $this->finishedOutput = FinishedOutput::WaitWhenUnsure;

        $outcome = $this->split(autoAccept: true, installer: self::createStub(StagedOutputInstaller::class), splitEvenly: true);

        self::assertTrue($outcome->isStaged());
        self::assertSame(NameMark::fromStars('*Finished Output* is *Wait When Unsure*, and the cut at 22:30 is at half of the file\'s length, so the parts wait in *Staged Files*.'), $outcome->reviewReason);
    }

    /** Wait When Unsure installs the parts of a split whose cut is at a chapter mark near where it was expected. */
    public function testWaitWhenUnsureInstallsASureCut(): void
    {
        $this->finishedOutput = FinishedOutput::WaitWhenUnsure;
        $installer = $this->createMock(StagedOutputInstaller::class);
        $installer->expects($this->once())->method('install')->willReturn(Result::successWithObject(ProcessOutcome::changed()));

        $outcome = $this->split(autoAccept: true, installer: $installer, splitEvenly: false, chapters: [0.0, 900.0, 1365.5, 1530.0, 2000.0]);

        self::assertFalse($outcome->isStaged());
        self::assertNull($outcome->reviewReason);
    }

    /**
     * The staged parts carry the timeline Adjust Cuts opens on: the cut the split was sent, which
     * is the black stretch's middle rounded down to a whole second, where it was expected, its
     * search window, every black stretch found there, every chapter mark, and the episode each
     * part becomes with the episodes a part may become.
     */
    public function testAStagedSplitKeepsEveryCandidateTheDetectionFound(): void
    {
        $outcome = $this->split(autoAccept: false, installer: self::createStub(StagedOutputInstaller::class), splitEvenly: false, black: 'black_start:50.5 black_end:52 black_duration:1.5', chapters: [0.0, 900.0, 2000.0]);

        self::assertNotNull($outcome->report);
        $timeline = $outcome->report->adjustment;
        self::assertSame('timeline', $timeline['kind'] ?? null);
        self::assertSame(2700.0, $timeline['duration'] ?? null);
        self::assertSame([1161.0], $timeline['cuts'] ?? null);
        self::assertSame([1380.0], $timeline['expected'] ?? null);
        self::assertSame([[1110.0, 1650.0]], $timeline['windows'] ?? null);
        self::assertSame([[1160.5, 1162.0]], $timeline['blacks'] ?? null);
        self::assertSame([900.0, 2000.0], $timeline['chapters'] ?? null);
        self::assertSame([1, 2], $timeline['parts'] ?? null);
        self::assertIsArray($timeline['episodes'] ?? null);
        self::assertSame([1, 2], array_column($timeline['episodes'], 'number'));
        $stored = \App\Tasks\Batch\Results\FileReport::fromJson($outcome->report->toJson(), $problem);
        self::assertEquals($timeline, $stored?->adjustment, 'the staged row keeps it, with a whole number of seconds read back as a number');
    }

    /** A file the task left whole because it found no break keeps the timeline, so a person can choose where to cut it. */
    public function testAFileLeftWholeKeepsTheTimeline(): void
    {
        $outcome = $this->split(autoAccept: false, installer: self::createStub(StagedOutputInstaller::class), splitEvenly: false);

        self::assertTrue($outcome->isSkipped());
        self::assertSame('timeline', $outcome->report?->adjustment['kind'] ?? null);
        self::assertSame([1350.0], $outcome->report->adjustment['cuts'] ?? null);
        self::assertStringContainsString(NameMark::fromStars('Set the cut yourself with *Choose Where to Cut*'), $outcome->report->details[0]->text ?? '');
    }

    /**
     * A plan cuts the file where the person set the cuts, to the thousandth, with no black
     * detection, and its parts become the episodes the person chose.
     */
    public function testAPlanCutsWhereThePersonSetTheCuts(): void
    {
        $this->plans = new \App\Tasks\Plans\TaskPlanRegistry();
        $plan = \App\Tasks\Plans\SplitCutsPlan::fromArray(['version' => 1, 'entries' => [
            ['media_file_id' => 7, 'path' => $this->source, 'cuts_ms' => [1325400], 'episodes' => [1, 2], 'hints' => ['chapters' => [900.0], 'faint' => [[950.0, 950.1]], 'scenes' => [960.5]]],
        ]])->getValue();
        $this->plans->initialize($plan, [$this->source => $plan->entries()[0]]);

        $outcome = $this->split(autoAccept: false, installer: self::createStub(StagedOutputInstaller::class), splitEvenly: false, black: 'black_start:50 black_end:52 black_duration:2');

        self::assertTrue($outcome->isStaged());
        self::assertSame(1325.4, $outcome->stagedFiles[1]->startSeconds, 'FFmpeg is asked for the cut to the thousandth');
        self::assertSame([1325.4], $outcome->report?->adjustment['cuts'] ?? null);
        self::assertSame([900.0], $outcome->report->adjustment['chapters'] ?? null, 'the earlier candidates stay');
        self::assertSame([[950.0, 950.1]], $outcome->report->adjustment['faint'] ?? null, 'the earlier nearly black screens stay');
        self::assertSame([960.5], $outcome->report->adjustment['scenes'] ?? null, 'the earlier scene changes stay');
        self::assertContains('Cut at 22:05.4, where you set the cut.', array_column(array_map(static fn($detail): array => ['text' => $detail->text], $outcome->report->details), 'text'));
    }

    /**
     * A stream copy starts a part on the first keyframe at or after its cut, so when that keyframe
     * lies after the cut the person set, the note says where the file was cut as well, to the tenth
     * as the Outputs panel gives it.
     */
    public function testASetCutMadeAtALaterKeyframeSaysWhereTheFileWasCut(): void
    {
        $this->plans = new \App\Tasks\Plans\TaskPlanRegistry();
        $plan = \App\Tasks\Plans\SplitCutsPlan::fromArray(['version' => 1, 'entries' => [
            ['media_file_id' => 7, 'path' => $this->source, 'cuts_ms' => [1325400], 'episodes' => [1, 2]],
        ]])->getValue();
        $this->plans->initialize($plan, [$this->source => $plan->entries()[0]]);
        $this->listedParts = [[0.0, 1326.042], [1326.042, 2700.0]];

        $outcome = $this->split(autoAccept: false, installer: self::createStub(StagedOutputInstaller::class), splitEvenly: false);

        self::assertTrue($outcome->isStaged());
        self::assertSame(1326.042, $outcome->stagedFiles[1]->startSeconds);
        $texts = array_map(static fn($detail): string => $detail->text, $outcome->report->details ?? []);
        self::assertContains('Cut at 22:06.0, at the first keyframe after 22:05.4, where you set the cut.', $texts);
        self::assertNotContains('Cut at 22:05.4, where you set the cut.', $texts);
    }

    /**
     * A split of several set cuts, one of them made at a later keyframe, names every cut where it was
     * made and where it was set, and before the cut each where it was set.
     */
    public function testSeveralSetCutsSayWhereTheFileWasCut(): void
    {
        $note = new \ReflectionMethod(SplitMultiEpisodeFile::class, 'setCutsNote');

        self::assertSame(
            'Cut at 1:01.0 and 2:04.2, at the first keyframes at or after 1:00.4 and 2:04.2, where you set the cuts.',
            $note->invoke(null, [60.449, 124.2], [0.0, 61.042, 124.2]),
        );
        self::assertSame('Cut at 1:00.4 and 2:04.2, where you set the cuts.', $note->invoke(null, [60.449, 124.2], null));
        self::assertSame('Cut at 1:00.4 and 2:04.2, where you set the cuts.', $note->invoke(null, [60.449, 124.2], [0.0, 60.45]), 'a part the list does not place keeps its set cut');
    }

    /** A set cut the file was cut at to the tenth keeps the note that says only where it was set. */
    public function testASetCutMadeWhereItWasSetKeepsItsNote(): void
    {
        $this->plans = new \App\Tasks\Plans\TaskPlanRegistry();
        $plan = \App\Tasks\Plans\SplitCutsPlan::fromArray(['version' => 1, 'entries' => [
            ['media_file_id' => 7, 'path' => $this->source, 'cuts_ms' => [1325400], 'episodes' => [1, 2]],
        ]])->getValue();
        $this->plans->initialize($plan, [$this->source => $plan->entries()[0]]);
        $this->listedParts = [[0.0, 1325.417], [1325.417, 2700.0]];

        $outcome = $this->split(autoAccept: false, installer: self::createStub(StagedOutputInstaller::class), splitEvenly: false);

        self::assertContains('Cut at 22:05.4, where you set the cut.', array_map(static fn($detail): string => $detail->text, $outcome->report->details ?? []));
    }

    /** A person's cut too near the end leaves a part shorter than a minute, so the file is not split. */
    public function testAPlanCutPastTheEndFails(): void
    {
        $this->plans = new \App\Tasks\Plans\TaskPlanRegistry();
        $plan = \App\Tasks\Plans\SplitCutsPlan::fromArray(['version' => 1, 'entries' => [
            ['media_file_id' => 7, 'path' => $this->source, 'cuts_ms' => [2680000], 'episodes' => [1, 2]],
        ]])->getValue();
        $this->plans->initialize($plan, [$this->source => $plan->entries()[0]]);

        $this->split(autoAccept: false, installer: self::createStub(StagedOutputInstaller::class), splitEvenly: false, expectFailure: null);
        $result = $this->lastResult;
        self::assertNotNull($result);

        self::assertTrue($result->isFailure());
        self::assertSame("The last part would be shorter than a minute, so the file was not split.\nThe last cut is at 44:40.0, and the file ends at 45:00.", $result->getMessage());
    }

    /** With Split Evenly When No Break Is Found on, a chapter mark still comes before the exact half. */
    public function testAnEvenSplitStillTakesTheChapterMark(): void
    {
        $outcome = $this->split(autoAccept: false, installer: self::createStub(StagedOutputInstaller::class), splitEvenly: true, chapters: [1340.0]);

        self::assertTrue($outcome->isStaged());
        self::assertNull($outcome->reviewReason);
        self::assertSame(1340.0, $outcome->stagedFiles[1]->startSeconds);
        self::assertSame('Cut at 22:20, at a chapter mark.' . ' ' . self::NO_KEYFRAME_NEAR, $outcome->report?->details[1]->text);
    }

    /**
     * Split Evenly When No Break Is Found decides only a cut that was found nowhere, so turning it
     * on leaves where a black screen is sought, and which one is found, as it is with the option off.
     */
    public function testSplitEvenlyDoesNotMoveWhereABlackScreenIsSought(): void
    {
        $black = 'black_start:268 black_end:270 black_duration:2';
        $off = $this->split(autoAccept: false, installer: self::createStub(StagedOutputInstaller::class), splitEvenly: false, black: $black);
        $this->setUp();
        $on = $this->split(autoAccept: false, installer: self::createStub(StagedOutputInstaller::class), splitEvenly: true, black: $black);

        self::assertNotNull($off->stagedFiles[1]->startSeconds);
        self::assertSame($off->stagedFiles[1]->startSeconds, $on->stagedFiles[1]->startSeconds);
    }

    /** A chapter mark outside the window is no break for the cut, so with the option off the file is not split. */
    public function testAChapterMarkOutsideTheWindowIsNotACut(): void
    {
        $outcome = $this->split(autoAccept: false, installer: self::createStub(StagedOutputInstaller::class), splitEvenly: false, chapters: [900.0]);

        self::assertSame(0, $this->segmentRuns);
        self::assertSame('No break between the episodes was found near 22:30, so the file is not split', $outcome->report?->summary);
    }

    /** A black screen near the expected cut wins over a chapter mark nearer still. */
    public function testABlackScreenWinsOverAChapterMark(): void
    {
        $installer = $this->createMock(StagedOutputInstaller::class);
        $installer->expects($this->once())->method('install')->willReturn(Result::successWithObject(ProcessOutcome::changed()));

        $outcome = $this->split(autoAccept: true, installer: $installer, splitEvenly: false, black: 'black_start:268 black_end:270 black_duration:2', chapters: [1380.0]);

        self::assertNull($outcome->reviewReason);
    }

    /**
     * Six episodes put the search windows 270 s either side of targets 450 s apart, so the
     * one chapter mark at 11:40 is the nearest mark for the first two cuts. Two equal cuts
     * would leave one part holding two episodes under one name, so the file is not cut.
     */
    public function testCutsCloserThanAMinuteLeaveTheFileUncut(): void
    {
        $this->source = $this->season . '/Show S01E01-E06 Six Titles.mkv';
        file_put_contents($this->source, 'original');

        $outcome = $this->split(autoAccept: false, installer: self::createStub(StagedOutputInstaller::class), splitEvenly: false, chapters: [700.0]);

        self::assertSame(0, $this->segmentRuns, 'the file is never cut');
        self::assertTrue($outcome->isSkipped());
        self::assertSame('Two cuts fall 0 seconds apart, at 11:40.0 and 11:40.0, so a part would be shorter than a minute and the file is not split', $outcome->report?->summary);
    }

    /**
     * Chapter marks at 11:40 and 12:39.96 are the nearest marks for the first two cuts. They
     * are 59.96 s apart, so the reason gives the gap in seconds and both times to the tenth,
     * and never reads as if the cuts were a whole minute apart.
     */
    public function testCutsJustUnderAMinuteApartGiveTheGapInSeconds(): void
    {
        $this->source = $this->season . '/Show S01E01-E06 Six Titles.mkv';
        file_put_contents($this->source, 'original');

        $outcome = $this->split(autoAccept: false, installer: self::createStub(StagedOutputInstaller::class), splitEvenly: false, chapters: [700.0, 759.96]);

        self::assertSame(0, $this->segmentRuns, 'the file is never cut');
        self::assertSame('Two cuts fall 59.96 seconds apart, at 11:40.0 and 12:39.9, so a part would be shorter than a minute and the file is not split', $outcome->report?->summary);
    }

    public function testABlackScreenNearTheExpectedCutInstallsWithAutoAcceptOn(): void
    {
        $installer = $this->createMock(StagedOutputInstaller::class);
        $installer->expects($this->once())->method('install')->willReturn(Result::successWithObject(ProcessOutcome::changed()));

        $outcome = $this->split(autoAccept: true, installer: $installer, splitEvenly: false, black: 'black_start:268 black_end:270 black_duration:2');

        self::assertFalse($outcome->isStaged());
        self::assertNull($outcome->reviewReason);
    }


    /** Failed installation removes temporary parts while preserving the original. */
    public function testFailedInstallationDiscardsTheCutParts(): void
    {
        $installer = $this->createMock(StagedOutputInstaller::class);
        $installer->expects(self::once())->method('install')->willReturn(Result::fileSystemFailure('install refused'));

        $this->split(autoAccept: true, installer: $installer, expectFailure: true);

        self::assertSame('original', file_get_contents($this->source));
        self::assertSame([], glob($this->season . '/.tmp' . '/*.mkv'));
    }

    /**
     * An install the run makes at once is recorded in Staged Files before it moves anything, so a
     * run stopped part way leaves a row whose Accept finishes the split. Once the install is done,
     * the row goes.
     */
    public function testAnAutoAcceptedSplitIsRecordedBeforeItsInstallAndForgottenAfter(): void
    {
        $steps = [];
        $holder = $this->createMock(StagedOutputHolder::class);
        $holder->expects($this->once())->method('recordBeforeInstall')->willReturnCallback(function (array $files, TaskRunFile $original, ?FileReport $report) use (&$steps): int {
            $steps[] = 'recorded';
            self::assertSame($this->source, $original->getRealPath());
            self::assertSame([StagedFileRole::Part, StagedFileRole::Part, StagedFileRole::Archive], array_map(static fn(mixed $file): ?StagedFileRole => $file instanceof StagedFile ? $file->role : null, $files));
            self::assertSame('Parts', $report?->details[0]->label, 'the row lists the parts');

            return 7;
        });
        $holder->expects($this->once())->method('forget')->with(7)->willReturnCallback(static function () use (&$steps): void {
            $steps[] = 'forgotten';
        });
        $holder->expects($this->never())->method('keepUnfinished');
        $installer = $this->createMock(StagedOutputInstaller::class);
        $installer->expects($this->once())->method('install')->willReturnCallback(static function () use (&$steps): Result {
            $steps[] = 'installed';

            return Result::successWithObject(ProcessOutcome::changed());
        });

        $this->split(autoAccept: true, installer: $installer, holder: $holder);

        self::assertSame(['recorded', 'installed', 'forgotten'], $steps);
    }

    /** An install that failed before it placed anything leaves no row, and its parts go, as before. */
    public function testAFailedInstallThatPlacedNothingLeavesNoRow(): void
    {
        $holder = $this->createMock(StagedOutputHolder::class);
        $holder->method('recordBeforeInstall')->willReturn(7);
        $holder->expects($this->once())->method('forget')->with(7);
        $holder->expects($this->never())->method('keepUnfinished');
        $installer = self::createStub(StagedOutputInstaller::class);
        $installer->method('install')->willReturn(Result::fileSystemFailure('install refused'));

        $this->split(autoAccept: true, installer: $installer, expectFailure: true, holder: $holder);

        self::assertSame('original', file_get_contents($this->source));
        self::assertSame([], glob($this->season . '/.tmp/*.mkv'));
    }

    /**
     * An install that failed after it placed a part keeps its row and the parts it has not placed,
     * because the library already holds that part beside the original, and only Accept can finish
     * the split from there. Without the row, no later run could split the file, because a file
     * already has the name of its part.
     */
    public function testAFailedInstallThatPlacedAPartKeepsItsRowAndTheRestOfTheParts(): void
    {
        $holder = $this->createMock(StagedOutputHolder::class);
        $holder->method('recordBeforeInstall')->willReturn(7);
        $holder->expects($this->never())->method('forget');
        $holder->expects($this->once())->method('keepUnfinished')->with(7);
        $installer = self::createStub(StagedOutputInstaller::class);
        $installer->method('install')->willReturnCallback(static function (array $files): Result {
            $first = $files[0];
            self::assertInstanceOf(StagedFile::class, $first);
            rename($first->tempPath, $first->finalPath);

            return Result::fileSystemFailure('The second part could not be moved.');
        });

        $this->split(
            autoAccept: true,
            installer: $installer,
            expectFailure: true,
            failureCause: NameMark::fromStars('Could not install every split part, so the split waits in *Staged Files*, where *Accept* puts the rest in place'),
            holder: $holder,
        );

        self::assertSame('original', file_get_contents($this->source));
        self::assertSame('segment 0', file_get_contents($this->season . '/Show S01E01 Both Titles.mkv'));
        self::assertCount(1, glob($this->season . '/.tmp/*.mkv') ?: [], 'the part not yet placed waits for Accept');
    }

    /** Installed parts and held parts keep the split report and its tag tones. */
    #[\PHPUnit\Framework\Attributes\DataProvider('reportCases')]
    public function testEachResultCarriesItsReport(bool $autoAccept, bool $splitEvenly, string $black): void
    {
        $logger = FileTransferFactory::silentLogger();
        $installer = new StagedOutputInstaller(
            $this->guardedTransfer(dirname($this->season), FileTransferFactory::sameDevice()),
            OutputTempPaths::alwaysReturning('/unused'),
            new ResultHandler($logger),
            $logger,
            self::createStub(FileInstaller::class),
            FixedLongNameConfig::policy(),
            self::createStub(JoinedInstallUndo::class),
        );
        $outcome = $this->split($autoAccept, $installer, $splitEvenly, $black);
        $staged = !$autoAccept;
        self::assertSame(\App\Tasks\Batch\Results\ItemResolution::Evaluated, $outcome->resolution);
        self::assertSame(!$staged, $outcome->changed);
        self::assertFalse($outcome->wouldChange);
        self::assertFalse($outcome->matched);
        self::assertSame($staged ? NameMark::fromStars('Split into 2 parts, waiting in *Staged Files*') : 'Split into 2 parts', $outcome->report?->summary);
        self::assertSame('Parts', $outcome->report->details[0]->label);
        self::assertSame(\App\Tasks\Batch\Results\FileReportTagTone::Added, $outcome->report->details[0]->tone);
        self::assertCount(2, $outcome->report->details[0]->items);
    }

    /** @return iterable<string, array{bool, bool, string}> */
    public static function reportCases(): iterable
    {
        yield 'install' => [true, true, ''];
        yield 'always wait' => [false, true, ''];
        yield 'a black screen near the cut' => [true, false, 'black_start:268 black_end:270 black_duration:2'];
    }

    /**
     * Another program, such as Sonarr with a better release, can put another file under the original's
     * name while the parts are written. The parts hold the old file, so they go and the new file stays,
     * where it went to the trash and left the library with the parts of the old one.
     */
    public function testAFileReplacedWhileItWasSplitStaysAndItsPartsGo(): void
    {
        foreach ([true, false] as $autoAccept) {
            file_put_contents($this->source, 'original');
            $this->meanwhile = function (): void {
                file_put_contents($this->source, 'a better release');
            };
            $installer = $this->createMock(StagedOutputInstaller::class);
            $installer->expects($this->never())->method('install');

            $this->split(autoAccept: $autoAccept, installer: $installer, expectFailure: null);

            self::assertTrue($this->lastResult?->isLogicFailure());
            self::assertSame('The file changed while it was split, so it was left as it is. Run the task again to split it.', $this->lastResult->getMessage());
            self::assertSame('a better release', file_get_contents($this->source));
            self::assertSame([], glob($this->season . '/.tmp/{,.}*S01E0*', GLOB_BRACE) ?: []);
        }
    }

    /**
     * A shorter file put in the original's place ends before the last cut, so FFmpeg writes no last part. The row
     * says that the file changed, as with one of the same length, and not what FFmpeg left out.
     */
    public function testAFileReplacedByAShorterOneWhileItWasSplitSaysThatItChanged(): void
    {
        $this->partsLeftOut = 2;
        $this->split(autoAccept: true, installer: self::createStub(StagedOutputInstaller::class), expectFailure: null);
        self::assertSame('Could not split the file', $this->lastResult?->getMessage(), 'a file that is still the same failed for a reason of its own');

        $this->meanwhile = function (): void {
            file_put_contents($this->source, 'short');
        };
        $this->split(autoAccept: true, installer: self::createStub(StagedOutputInstaller::class), expectFailure: null);

        self::assertSame('The file changed while it was split, so it was left as it is. Run the task again to split it.', $this->lastResult->getMessage());
        self::assertSame('short', file_get_contents($this->source));
        self::assertSame([], glob($this->season . '/.tmp/{,.}*S01E0*', GLOB_BRACE) ?: []);
    }

    /** The original's entry holds the file as the split read it, so Accept refuses one that changed since. */
    public function testTheOriginalsEntryHoldsTheFileAsTheSplitReadIt(): void
    {
        $outcome = $this->split(autoAccept: false, installer: self::createStub(StagedOutputInstaller::class));

        $archive = array_last($outcome->stagedFiles);
        self::assertSame(StagedFileRole::Archive, $archive?->role);
        self::assertTrue($archive->sourceStamp()?->matches(\App\Core\Files\FileStamp::of($this->source)));
    }

    /** An archive refusal removes temporary parts and reports the archive cause. */
    public function testArchiveFailureCarriesItsCause(): void
    {
        $trash = self::createStub(\App\Library\Cleanup\TrashPathProvider::class);
        $trash->method('unavailableReason')->willReturn('');
        $trash->method('getTrashFile')->willReturn(Result::fileSystemFailure('archive tool /private/path'));
        $this->split(
            autoAccept: false,
            installer: self::createStub(StagedOutputInstaller::class),
            expectFailure: true,
            trashPaths: $trash,
            failureCause: "Could not choose the original file's archive destination",
        );
        self::assertSame('original', file_get_contents($this->source));
        self::assertSame([], glob($this->season . '/.tmp/*.mkv'));
    }

    /**
     * What a search found, whose times a test counts from the start of the window, at the times FFmpeg
     * gives them, which count from its seek. The `trim` filter names how far in the window starts.
     */
    private static function inTheWindow(string $output, CommandLine $command): string
    {
        $start = preg_match('/trim=start=([0-9.]+)/', $command->render(), $trim) === 1 ? (float) $trim[1] : 0.0;

        return (string) preg_replace_callback(
            '/((?:black|silence)_(?:start|end):\s*)([0-9.]+)/',
            static fn(array $time): string => $time[1] . ((float) $time[2] + $start),
            $output,
        );
    }

    private function faintDetector(string $output): \App\MediaProcessing\Splitting\FaintCutDetector
    {
        $found = $output;
        $runner = self::createStub(\App\Core\Process\CommandRunner::class);
        $runner->method('run')->willReturnCallback(static function (CommandLine $command) use ($output, &$found): Result {
            $found = self::inTheWindow($output, $command);

            return Result::success();
        });
        $runner->method('output')->willReturnCallback(static function () use (&$found): string {
            return $found;
        });

        return new \App\MediaProcessing\Splitting\FaintCutDetector($runner, self::createStub(ResultHandler::class), self::createStub(\App\Core\Logging\LoggerInterface::class), ToolPaths::offPath());
    }

    /**
     * @param list<float> $chapters The chapter starts ffprobe reports.
     * @param bool|null $expectFailure Null returns whatever processItem() answered in $lastResult.
     */
    private function split(bool $autoAccept, StagedOutputInstaller $installer, bool $splitEvenly = true, string $black = '', ?bool $expectFailure = false, ?\App\Library\Cleanup\TrashPathProvider $trashPaths = null, string $failureCause = 'Could not install the split parts', array $chapters = [], ?StagedOutputHolder $holder = null): ProcessOutcome
    {
        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $config->method('getTrashDir')->willReturn('');
        $masterOptions->method('isDryRun')->willReturn(false);
        $masterOptions->method('getFinishedOutputValue')->willReturn(($this->finishedOutput ?? ($autoAccept ? FinishedOutput::Install : FinishedOutput::AlwaysWait))->value);

        $mediainfo = self::createStub(MediaInfoService::class);
        $mediainfo->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject(
            new MediaInfoRecord(general: new MediaInfoGeneral(duration: 2700.0)),
        ));

        $ffmpeg = $this->scriptedFfmpeg($black);
        $logger = FileTransferFactory::silentLogger();
        $resultHandler = new ResultHandler($logger);
        $splitter = new MediaSplitter(
            new SplitSegmentNamer(),
            $ffmpeg,
            $resultHandler,
            $logger,
            ToolPaths::offPath(),
            $this->guardedTransfer(dirname($this->season), FileTransferFactory::sameDevice()),
            OutputTempPaths::under($this->season . '/.tmp'),
            namePolicy: \Tests\Support\Config\FixedLongNameConfig::policy(),
            partWriter: \Tests\Support\SplitPartWriterFactory::plain(),
            exactCutter: \Tests\Support\ExactCutterFactory::unread(),
            trackProperties: \Tests\Support\TrackPropertiesFactory::none(),
            partLines: \Tests\Support\KeyframePartLinesFactory::none(),
            leadingPictures: \Tests\Support\LeadingPicturesFactory::none(),
        );

        $runOptions = new TaskRunOptions();
        $runOptions->initialize([SplitMultiEpisodeFile::SPLIT_EVENLY => $splitEvenly]);

        $task = new SplitMultiEpisodeFile(
            $config,
            $logger,
            $resultHandler,
            $mediainfo,
            $splitter,
            \Tests\Support\SplitCutFinderFactory::with(new BlackScreenDetector($ffmpeg, $resultHandler, $logger, ToolPaths::offPath()), \Tests\Support\FfprobeChaptersFactory::at(...$chapters), $this->faint === '' ? null : $this->faintDetector($this->faint)),
            $this->resolverParsingFromTheFilename(),
            new SplitSegmentNamer(),
            $trashPaths ?? \Tests\Support\TrashPathProviderFactory::create($config, new \App\Core\Process\RuntimeProcessContext(), self::createStub(TitlePathResolver::class), new \App\Core\Utils\UniquePathBuilder(), new \App\Core\Utils\DirectoryMaker(), \Tests\Support\Files\FixedDirectoryWriteAccess::allWritable()),
            $runOptions,
            $installer,
            \Tests\Support\Tasks\LiveFileQueryFactory::create(),
            \Tests\Support\SplitSubtitleCutters::under($this->season . '/.tmp'),
            $this->subtitleRows ?? self::createStub(\App\MediaProcessing\Splitting\SplitSidecarRows::class),
            $holder ?? self::createStub(StagedOutputHolder::class),
            FileTransferFactory::sidecarFiles(),
            $this->plans ?? new \App\Tasks\Plans\TaskPlanRegistry(),
            \Tests\Support\SeriesEpisodeLengths::unknown(),
            \Tests\Support\ExactCutterFactory::unread(),
        );

        // The batch processor sets this from the task's declaration and the run's options.
        $item = new TaskRunFile($this->source);
        $item->setHoldsOutput(!$autoAccept);
        $result = $task->processItem($item);
        $this->lastResult = $result;
        if ($expectFailure === null) {
            return ProcessOutcome::failed();
        }
        if ($expectFailure) {
            self::assertTrue($result->isFileSystemFailure());
            $report = \App\Tasks\Batch\Results\FileReport::failure($result);
            self::assertSame($failureCause, $report->summary);
            self::assertStringNotContainsString($this->source, $report->summary);
            return ProcessOutcome::failed();
        }
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        return $outcome;
    }

    /**
     * Blackdetect reports `$black`, with times from the start of its search window, and the
     * segment muxer writes one file per episode.
     */
    private function scriptedFfmpeg(string $black): CommandRunner
    {
        $found = $black;
        $runner = self::createStub(CommandRunner::class);
        $runner->method('output')->willReturnCallback(static function () use (&$found): string {
            return $found;
        });
        $runner->method('run')->willReturnCallback(function (CommandLine $command) use ($black, &$found): Result {
            $argv = $command->argv();
            $found = self::inTheWindow($black, $command);
            if (!in_array('segment', $argv, true)) {
                return Result::success();
            }
            $this->segmentRuns++;
            ($this->meanwhile ?? static fn(): null => null)();
            $times = $argv[array_search('-segment_times', $argv, true) + 1] ?? '';
            $template = (string) end($argv);
            for ($i = 0; $i <= count(explode(',', (string) $times)) - $this->partsLeftOut; $i++) {
                file_put_contents(str_replace(['%03d', '%%'], [str_pad((string) $i, 3, '0', STR_PAD_LEFT), '%'], $template), 'segment ' . $i);
            }
            if ($this->listedParts !== []) {
                $list = (string) ($argv[array_search('-segment_list', $argv, true) + 1] ?? '');
                file_put_contents($list, implode("\n", array_map(static fn(array $part): string => sprintf('part.mkv,%.6f,%.6f', $part[0], $part[1]), $this->listedParts)) . "\n");
            }

            return Result::success();
        });

        return $runner;
    }
}
