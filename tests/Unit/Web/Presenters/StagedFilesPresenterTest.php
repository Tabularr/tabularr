<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\SettingsRegistry;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\PathNormalizer;
use App\Library\Cleanup\TrashPathProvider;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\Staging\WaitWhenUnsureSentence;
use App\Tasks\User\Convert\ConvertToMp4;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use App\Web\Presenters\StagedFilesPresenter;
use App\Web\Presenters\StagedFilesQuery;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * @phpstan-import-type StagedPageView from StagedFilesPresenter
 * @phpstan-import-type StagedRowView from StagedFilesPresenter
 * @phpstan-import-type StagedStandInView from StagedFilesPresenter
 * @phpstan-type WholePageView array{
 *     totals: array{count: int, originals: string, outputs: string, change: string, state: string, replaces: bool, added: string},
 *     installing: int,
 *     pills: list<array{taskKey: string, label: string, icon: string, count: int}>,
 *     needsLook: int,
 *     runs: list<array{jobId: int, label: string, icon: string, trigger: string, startedAt: string, count: int}>,
 *     filter: array{task: string, job: int, search: string, runLabel: string},
 *     pagination: array{page: int, pageSize: int, total: int, totalPages: int, rangeStart: int, rangeEnd: int},
 *     sort: array{column: string, direction: string, headers: array<string, array{next: string, arrow: string, aria: string}>},
 *     rows: list<StagedRowView>,
 *     installingRows: list<StagedRowView>,
 * }
 *
 * The Staged files page's view model: totals across every row, a pill per task and an entry
 * per run, the page of rows a filter matches, and each row's size change, parts and timeline.
 */
final class StagedFilesPresenterTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    use \Tests\Support\Temp\CreatesTemporaryDirectories;

    use \Tests\Support\Staging\WaitingRowsTable;

    public function testTotalsPillsAndRunsCoverEveryRow(): void
    {
        $model = $this->present($this->presenter(), [
            $this->row(1, 12, TaskKeys::of(SplitMultiEpisodeFile::class), 2_000_000_000, 1_990_000_000),
            $this->row(2, 12, TaskKeys::of(SplitMultiEpisodeFile::class), 1_000_000_000, 990_000_000),
            $this->row(3, 13, TaskKeys::of(ConvertToMp4::class), 1_000_000_000, 500_000_000),
        ], [12 => self::assertSucceeded(TaskJob::fromRow(['id' => 12, 'task_key' => TaskKeys::of(SplitMultiEpisodeFile::class), 'trigger_source' => 'schedule', 'started_at' => '2026-09-24 09:00:00']))]);

        self::assertSame(3, $model['totals']['count']);
        self::assertSame('smaller', $model['totals']['state']);
        self::assertSame('−496 MB, 87%', $model['totals']['change']);
        self::assertSame([[TaskKeys::of(ConvertToMp4::class), 1], [TaskKeys::of(SplitMultiEpisodeFile::class), 2]], array_map(
            static fn(array $pill): array => [$pill['taskKey'], $pill['count']],
            $model['pills'],
        ), 'each task in the order of its newest row');
        self::assertSame([13, 12], array_column($model['runs'], 'jobId'));
        self::assertSame('Started on schedule', $model['runs'][1]['trigger']);
        self::assertSame('2026-09-24 09:00:00', $model['runs'][1]['startedAt']);
        self::assertSame('', $model['runs'][0]['trigger'], 'a run whose job is gone names no one');
        self::assertSame('2026-09-24 10:00:00', $model['runs'][0]['startedAt'], 'and starts when its newest row was staged');
    }

    /**
     * The Outputs panel writes a split's cuts and its parts' starts to the tenth, as the Task
     * Monitor and the row's note write a cut a person set, so a cut sent as 69.999 s reads 1:10.0
     * on the strip and as part 2's start rather than 1:10.
     */
    public function testTheOutputsPanelWritesCutsAndPartStartsToTheTenth(): void
    {
        $row = new StagedOutput(
            id: 1,
            jobId: 12,
            taskKey: TaskKeys::of(SplitMultiEpisodeFile::class),
            mediaFileId: 41,
            sourcePath: '/tv/Show/Season 01/Show S01E01-E02.mkv',
            sourceSize: 2_000_000_000,
            sourceMtime: 1,
            files: [
                new StagedFile('/tv/Show/Season 01/.tmp/p1.mkv', '/tv/Show/Season 01/Show S01E01.mkv', StagedFileRole::Part, OutputKind::AddIndependent, 0.0, 69.999),
                new StagedFile('/tv/Show/Season 01/.tmp/p2.mkv', '/tv/Show/Season 01/Show S01E02.mkv', StagedFileRole::Part, OutputKind::AddIndependent, 69.999, 1281.46),
            ],
            bytes: 1_999_000_000,
            stagedAt: '2026-09-24 10:00:00',
        );

        $presented = $this->present($this->presenter(), [$row], [])['rows'][0];

        self::assertSame(['0:00.0', '1:10.0'], array_column($presented['outputs'], 'start'));
        self::assertSame(['0:00.0', '1:10.0'], array_column($presented['cuts'], 'at'));
        self::assertSame(['1:09', '21:21'], array_column($presented['outputs'], 'length'), 'the length of a part keeps whole seconds, as a player shows it');
    }

    /**
     * The segment list can end a part a frame before the next part starts, so the strip names each
     * cut where its part starts, as the part's Starts column and the row's note do, rather than where
     * the parts before it add up to.
     */
    public function testTheStripNamesACutWhereItsPartStarts(): void
    {
        $row = new StagedOutput(
            id: 1,
            jobId: 12,
            taskKey: TaskKeys::of(SplitMultiEpisodeFile::class),
            mediaFileId: 41,
            sourcePath: '/tv/Show/Season 01/Show S01E01-E02.mkv',
            sourceSize: 2_000_000_000,
            sourceMtime: 1,
            files: [
                new StagedFile('/tv/Show/Season 01/.tmp/p1.mkv', '/tv/Show/Season 01/Show S01E01.mkv', StagedFileRole::Part, OutputKind::AddIndependent, 0.0, 62.082),
                new StagedFile('/tv/Show/Season 01/.tmp/p2.mkv', '/tv/Show/Season 01/Show S01E02.mkv', StagedFileRole::Part, OutputKind::AddIndependent, 62.124, 60.0),
            ],
            bytes: 1_999_000_000,
            stagedAt: '2026-09-24 10:00:00',
        );

        $presented = $this->present($this->presenter(), [$row], [])['rows'][0];

        self::assertSame(['0:00.0', '1:02.1'], array_column($presented['outputs'], 'start'));
        self::assertSame(['0:00.0', '1:02.1'], array_column($presented['cuts'], 'at'));
    }

    /**
     * A split's parts each have a start and a length, the timeline puts each cut at its share
     * of the whole, and the archive entry, which names the original, is not an output.
     */
    public function testASplitRowListsItsPartsOnATimeline(): void
    {
        $row = $this->row(1, 12, TaskKeys::of(SplitMultiEpisodeFile::class), 2_000_000_000, 1_999_000_000);

        $presented = $this->present($this->presenter(), [$row], [])['rows'][0];

        self::assertTrue($presented['isSplit']);
        self::assertSame([['text' => '2 parts', 'kind' => 'split']], $presented['tags']);
        self::assertSame(['0:00.0', '22:31.0'], array_column($presented['outputs'], 'start'));
        self::assertSame(['22:31', '22:29'], array_column($presented['outputs'], 'length'));
        self::assertSame([0, 1], array_column($presented['outputs'], 'index'));
        self::assertEqualsWithDelta(50.04, $presented['cuts'][1]['share'], 0.01);
        self::assertSame('22:31.0', $presented['cuts'][1]['at']);
        self::assertSame('same', $presented['size']['state'], 'within half a percent reads as the same size');
    }

    /**
     * On a page with rows that add a file and a row that replaces one, Originals, Outputs, and
     * Change count only the row that replaces, and the added files have a total of their own.
     */
    public function testAddedFilesHaveATotalOfTheirOwnBesideTheFilesThatReplace(): void
    {
        $rows = [new StagedOutput(1, 12, TaskKeys::of(ConvertToMp4::class), 41, '/tv/Show/a.en.srt', 40, 1, [
            new StagedFile('/tv/Show/.tmp/a.en.1a2b3c4d.srt', '/tv/Show/a.en.srt', StagedFileRole::InPlace),
        ], 1661, '2026-09-24 10:00:00')];
        foreach ([2, 3, 4] as $id) {
            $rows[] = new StagedOutput($id, 12, TaskKeys::of(ConvertToMp4::class), 40 + $id, '/tv/Show/' . $id . '.mkv', 3_580_000_000, 1, [
                new StagedFile('/tv/Show/.tmp/' . $id . '.1a2b3c4d.srt', '/tv/Show/' . $id . '.en.srt', StagedFileRole::Beside),
            ], 1661, '2026-09-24 10:00:00');
        }
        $model = $this->present($this->presenter(), $rows, []);

        self::assertSame(['count' => 4, 'originals' => '40 B', 'outputs' => '1.62 KB', 'change' => '+2 KB, 4153%', 'state' => 'larger', 'replaces' => true, 'added' => '+4.87 KB'], $model['totals']);
    }

    public function testARowThatOnlyAddsAFileBesideItsOriginalHasNoOriginalToCompareWith(): void
    {
        $row = new StagedOutput(1, 12, TaskKeys::of(ConvertToMp4::class), 41, '/tv/Show/a.mkv', 3_580_000_000, 1, [
            new StagedFile('/tv/Show/.tmp/a.1a2b3c4d.srt', '/tv/Show/a.en.srt', StagedFileRole::Beside),
        ], 71_014, '2026-09-24 10:00:00');
        $model = $this->present($this->presenter(), [$row], []);

        self::assertSame(['count' => 1, 'originals' => '0 B', 'outputs' => '0 B', 'change' => '', 'state' => 'same', 'replaces' => false, 'added' => '+69.35 KB'], $model['totals']);
        $view = $model['rows'][0];
        self::assertSame([true, 'added', 0], [$view['size']['added'], $view['size']['state'], $view['originalBytes']]);
        self::assertSame('Accept adds this new file beside its original, which stays where it is.', $view['size']['tip']);
        self::assertSame('Install the new file beside its original', $view['acceptTip']);
    }

    public function testAnOutputLargerThanItsOriginalIsMarked(): void
    {
        $presented = $this->present($this->presenter(), [$this->row(1, 12, TaskKeys::of(ConvertToMp4::class), 1_000_000_000, 1_020_000_000)], [])['rows'][0];

        self::assertSame('larger', $presented['size']['state']);
        self::assertSame('+19 MB', $presented['size']['diff']);
        self::assertSame(100.0, $presented['size']['fill']);
        self::assertSame('102%', $presented['size']['percent']);
    }

    public function testARowSaysWhetherRejectMovesItsOutputsToTheTrash(): void
    {
        $row = static fn(int $id, string $folder): StagedOutput => new StagedOutput(
            id: $id,
            jobId: 12,
            taskKey: 'convert',
            mediaFileId: 40 + $id,
            sourcePath: $folder . '/a.mkv',
            sourceSize: 100,
            sourceMtime: 1,
            files: [new StagedFile($folder . '/.tmp/a.1.mkv', $folder . '/a.mkv', StagedFileRole::Replacement)],
            bytes: 80,
            stagedAt: '2026-09-24 10:00:00',
        );
        $trash = self::createStub(TrashPathProvider::class);
        $folders = [$this->createTemporaryDirectory('staged-trash-a'), $this->createTemporaryDirectory('staged-trash-b')];
        $trash->method('decidingFolder')->willReturnCallback(static fn(string $path): string => $folders[str_starts_with($path, '/tv/') ? 0 : 1]);
        $trash->method('unavailableReason')->willReturnCallback(static fn(string $path): string => str_starts_with($path, '/tv/') ? '' : 'The library folder /films is not reachable.');
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('get')->willReturn(null);
        $presenter = new StagedFilesPresenter($registry, new ByteFormatter(), \Tests\Support\Files\ProbeGuardFactory::probesEverything(), $trash);

        $rows = $this->present($presenter, [$row(1, '/tv/Show'), $row(2, '/films/Heat')], [])['rows'];

        self::assertSame([2 => false, 1 => true], array_column($rows, 'trashed', 'id'));
    }

    /**
     * A trash folder on storage the guard has given up on is not asked again on a page, and
     * Reject reads as deleting there. A share whose server went silent holds the first call
     * that opens it, measured at over two minutes for one `is_dir()` on Windows.
     */
    public function testATrashFolderTheGuardGaveUpOnIsNotAskedAndRejectIsRed(): void
    {
        $trashDir = PathNormalizer::normalize($this->createTemporaryDirectory('staged-trash'));
        $config = self::createStub(\App\Config\Config::class);
        $config->method('getTrashDir')->willReturn($trashDir);
        $trash = new TrashPathProvider(
            \Tests\Support\TrashLocationsFactory::forConfig($config),
            new \App\Core\Process\RuntimeProcessContext(),
            self::createStub(\App\Library\Paths\TitlePathResolver::class),
            self::createStub(\App\Library\Paths\MediaTypeClassifier::class),
            new \App\Core\Utils\UniquePathBuilder(),
            self::createStub(\App\Core\Files\FileTransfer::class),
            self::createStub(\App\Core\Process\CommandRunner::class),
            new \App\Core\Utils\ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class)),
            new \Tests\Support\RecordedTrashMoves(),
        );
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('get')->willReturn(null);
        $row = new StagedOutput(1, 12, 'convert', 41, '/tv/Show/a.mkv', 100, 1, [
            new StagedFile('/tv/Show/.tmp/a.1.mkv', '/tv/Show/a.mkv', StagedFileRole::Replacement),
        ], 80, '2026-09-24 10:00:00');

        $answering = new StagedFilesPresenter($registry, new ByteFormatter(), \Tests\Support\Files\ProbeGuardFactory::probesEverything(), $trash);
        self::assertTrue($this->present($answering, [$row], [])['rows'][0]['trashed'], 'A trash folder that answers takes the output.');

        $guard = \Tests\Support\Files\ProbeGuardFactory::skipping($trashDir);
        $silent = new StagedFilesPresenter($registry, new ByteFormatter(), $guard, $trash);

        self::assertFalse($this->present($silent, [$row], [])['rows'][0]['trashed']);
    }

    public function testATaskReportsTagsBecomeTheRowsChips(): void
    {
        $row = new StagedOutput(
            id: 1,
            jobId: 12,
            taskKey: TaskKeys::of(EditTracks::class),
            mediaFileId: 40,
            sourcePath: '/tv/Show/a.mkv',
            sourceSize: 100,
            sourceMtime: 1,
            files: [new StagedFile('/tv/Show/.tmp/a.1.mkv', '/tv/Show/a.mkv', StagedFileRole::Replacement)],
            bytes: 80,
            stagedAt: '2026-09-24 10:00:00',
            report: FileReport::summary('Removed 3 audio tracks')->withDetail(FileReportDetail::tags('Audio tracks removed', [['text' => 'German'], ['text' => 'French'], ['text' => 'Commentary']], FileReportTagTone::Removed)),
        );

        $presented = $this->present($this->presenter(), [$row], [])['rows'][0];

        self::assertSame([['text' => '3 audio tracks removed', 'kind' => '']], $presented['tags']);
        self::assertTrue($presented['hasChanges']);
    }

    public function testARowItsTaskWasUnsureOfCarriesTheReasonAChipAndThePillCount(): void
    {
        $reason = 'No black screen near 22:31, so the cut is at the chapter mark at 22:40. Play from the cut to check where episode 2 starts.';
        $unsure = new StagedOutput(
            id: 1,
            jobId: 12,
            taskKey: TaskKeys::of(SplitMultiEpisodeFile::class),
            mediaFileId: 40,
            sourcePath: '/tv/Show/a.mkv',
            sourceSize: 100,
            sourceMtime: 1,
            files: [],
            bytes: 99,
            stagedAt: '2026-09-24 10:00:00',
            reviewReason: $reason,
        );

        $presented = $this->present($this->presenter(), [$unsure, $this->row(2, 12, TaskKeys::of(SplitMultiEpisodeFile::class), 100, 99)], []);

        self::assertSame(1, $presented['needsLook']);
        self::assertSame($reason, $presented['rows'][1]['reviewReason']);
        self::assertContains(['text' => 'Needs a look', 'kind' => 'warn'], $presented['rows'][1]['tags']);
        self::assertNull($presented['rows'][0]['reviewReason']);
        self::assertNotContains(['text' => 'Needs a look', 'kind' => 'warn'], $presented['rows'][0]['tags']);
    }

    /**
     * The page already shows that a row waits, so the reason Wait When Unsure kept it is given
     * alone, while the task monitor keeps the whole sentence. That holds for every task that can be
     * unsure, and a reason of another kind is given as it is.
     */
    public function testARowKeptByWaitWhenUnsureGivesOnlyTheReason(): void
    {
        $split = WaitWhenUnsureSentence::of('the cut at 10:28 can be in a dark scene', 'the parts wait');
        $join = WaitWhenUnsureSentence::of('the part movie - cd2.avi may be a sample or an extra, because it is 0:02 long, a fifth of the longest part or less', 'the joined file waits');
        $other = 'The subtitle a.sub has no cue times, so it goes to the trash whole and no part gets it.';
        $report = static fn(string $reason): FileReport => FileReport::summary('Split into 2 parts, waiting in Staged Files')->withDetail(FileReportDetail::text($reason));
        $row = static fn(int $id, string $reason): StagedOutput => new StagedOutput($id, 12, TaskKeys::of(SplitMultiEpisodeFile::class), 40 + $id, '/tv/Show/a' . $id . '.mkv', 100, 1, [], 99, '2026-09-24 10:00:00', $report($reason), $reason);

        $rows = $this->present($this->presenter(), [$row(1, $split), $row(2, $join), $row(3, $other)], [])['rows'];

        self::assertSame(
            [
                3 => $other,
                2 => 'The part movie - cd2.avi may be a sample or an extra, because it is 0:02 long, a fifth of the longest part or less.',
                1 => 'The cut at 10:28 can be in a dark scene.',
            ],
            array_column($rows, 'reviewReason', 'id'),
        );
        self::assertSame([[], [], []], array_column($rows, 'notes'), 'the whole sentence is not given again as a note');
    }

    /**
     * A far cut's reason already says how far the cut is from where it was expected, so the row
     * leaves out the cut line that says it again and keeps the report's other sentences, while a
     * row whose reason is another doubt keeps its cut line.
     */
    public function testAFarCutsRowSaysTheDistanceOnce(): void
    {
        $far = WaitWhenUnsureSentence::of('the cut at 4:50 lies 0:39 before the expected 5:29', 'the parts wait');
        $dark = WaitWhenUnsureSentence::of('the cut at 4:50 can be in a dark scene', 'the parts wait');
        $keyframes = 'The keyframes near a cut could not be read, so its part starts on the first keyframe after the whole second before the cut.';
        $report = static fn(string $cut, string $reason): FileReport => FileReport::summary('Split into 2 parts, waiting in Staged Files')
            ->withDetail(FileReportDetail::text($cut . ' ' . $keyframes))
            ->withDetail(FileReportDetail::text($reason));
        $row = static fn(int $id, string $cut, string $reason): StagedOutput => new StagedOutput($id, 12, TaskKeys::of(SplitMultiEpisodeFile::class), 40 + $id, '/tv/Show/a' . $id . '.mkv', 100, 1, [], 99, '2026-09-24 10:00:00', $report($cut, $reason), $reason);

        $rows = $this->present($this->presenter(), [
            $row(1, 'Cut at 4:50, at a black screen 0:39 before the expected 5:29.', $far),
            $row(2, 'Cut at 4:50, at a nearly black screen.', $dark),
        ], [])['rows'];

        self::assertSame(
            [2 => ['Cut at 4:50, at a nearly black screen. ' . $keyframes], 1 => [$keyframes]],
            array_column($rows, 'notes', 'id'),
        );
        self::assertSame('The cut at 4:50 lies 0:39 before the expected 5:29.', $rows[1]['reviewReason']);
    }

    /**
     * A conversion's sentence about the sizes before and after repeats what the row's sizes show,
     * so the row leaves it out, while the task monitor, which shows no sizes, keeps it.
     */
    public function testARowLeavesOutTheReportsSentenceAboutTheSizesItShows(): void
    {
        $report = \App\Tasks\User\Convert\ConversionReport::of('/tv/Show/ep.mp4', '/tv/Show/.tmp/ep.1a2b3c4d.mkv', 4_820_000_000, 4_800_000_000)
            ->withDetail(FileReportDetail::text('Another sentence of the run.'));
        $row = new StagedOutput(1, 12, TaskKeys::of(\App\Tasks\User\Convert\ConvertToMkv::class), 41, '/tv/Show/ep.mp4', 4_820_000_000, 1, [], 4_800_000_000, '2026-09-24 10:00:00', $report);

        self::assertSame(['Another sentence of the run.'], $this->present($this->presenter(), [$row], [])['rows'][0]['notes']);
        self::assertSame('4.49 GB to 4.47 GB, about the same size', $report->details[0]->text);
    }

    /**
     * A row says what the task monitor says below the file: the report's sentences, such as why a
     * split's cut is where it is, apart from the reason a look is asked for, which the row's warn
     * line already gives.
     */
    public function testARowCarriesTheReportsSentencesApartFromItsReasonForALook(): void
    {
        $note = 'No black screen or chapter mark near 22:30, so the cut is at the exact half.';
        $look = 'The subtitle a.sub has no cue times, so it goes to the trash whole and no part gets it.';
        $report = FileReport::summary('Split into 2 parts, waiting in Staged Files')
            ->withDetail(FileReportDetail::tags('Parts', [['text' => 'a - S01E01.mkv']], FileReportTagTone::Added))
            ->withDetail(FileReportDetail::text($note))
            ->withDetail(FileReportDetail::text($look));
        $split = static fn(int $id, ?string $reason): StagedOutput => new StagedOutput($id, 12, TaskKeys::of(SplitMultiEpisodeFile::class), 40 + $id, '/tv/Show/a' . $id . '.mkv', 100, 1, [], 99, '2026-09-24 10:00:00', $report, $reason);

        $rows = $this->present($this->presenter(), [$split(1, null), $split(2, $look), $this->row(3, 12, TaskKeys::of(SplitMultiEpisodeFile::class), 100, 99)], [])['rows'];

        self::assertSame([3, 2, 1], array_column($rows, 'id'));
        self::assertSame([], $rows[0]['notes']);
        self::assertSame([$note], $rows[1]['notes']);
        self::assertSame([$note, $look], $rows[2]['notes']);
    }

    /**
     * A row's sentences name a track's format as the media table and the task monitor do, TrueHD
     * for MediaInfo's "MLP FBA", while the setting that turns those names on is on.
     */
    public function testARowNamesTheFormatsOfItsReportAsTheMediaTableDoes(): void
    {
        $report = FileReport::summary('Added 1 stereo AAC track')
            ->withDetail(FileReportDetail::text('Tabularr is unsure of the main track, because English, Audio 1, MLP FBA came first.')->withFormats([['kind' => 'audio', 'format' => 'MLP FBA']]));
        $table = self::tableHolding([new StagedOutput(1, 12, TaskKeys::of(ConvertToMp4::class), 41, '/movies/Film.mkv', 100, 1, [], 99, '2026-09-24 10:00:00', $report)]);
        $query = new StagedFilesQuery();
        $summary = self::assertSucceeded($table->waitingSummary([]));
        $page = self::assertSucceeded($table->waitingPage($query->filter(), $query->sort->order(), $query->descending, $query->page, $query->pageSize, []));

        self::assertSame(['Tabularr is unsure of the main track, because English, Audio 1, TrueHD came first.'], self::whole($this->presenter()->present($summary, $page, [], [], $query, [], friendlyLabels: true))['rows'][0]['notes']);
        self::assertSame(['Tabularr is unsure of the main track, because English, Audio 1, MLP FBA came first.'], self::whole($this->presenter()->present($summary, $page, [], [], $query, [], friendlyLabels: false))['rows'][0]['notes']);

        // The same sentence as the reason a look is asked for stands once, named the same way.
        $table = self::tableHolding([new StagedOutput(1, 12, TaskKeys::of(ConvertToMp4::class), 41, '/movies/Film.mkv', 100, 1, [], 99, '2026-09-24 10:00:00', $report, $report->details[0]->text)]);
        $page = self::assertSucceeded($table->waitingPage($query->filter(), $query->sort->order(), $query->descending, $query->page, $query->pageSize, []));
        $row = self::whole($this->presenter()->present($summary, $page, [], [], $query, [], friendlyLabels: true))['rows'][0];
        self::assertSame(['Tabularr is unsure of the main track, because English, Audio 1, TrueHD came first.', []], [$row['reviewReason'], $row['notes']]);
    }

    /**
     * A split whose own run is putting it in place carries the row the run wrote before its first
     * move, with the reason a stopped install gives. Until the run ends, the row says Installing,
     * its Accept is off, and it is not counted under Needs a look or matched by that filter.
     */
    public function testARowItsRunIsInstallingSaysInstallingAndNeedsNoLook(): void
    {
        $installing = new StagedOutput(
            id: 1,
            jobId: 12,
            taskKey: TaskKeys::of(SplitMultiEpisodeFile::class),
            mediaFileId: 40,
            sourcePath: '/tv/Show/a.mkv',
            sourceSize: 100,
            sourceMtime: 1,
            files: [],
            bytes: 99,
            stagedAt: '2026-09-24 10:00:00',
            reviewReason: StagedOutputRepository::INSTALL_UNFINISHED,
        );

        $presented = $this->present($this->presenter(), [$installing], [], [], new StagedFilesQuery(), [1 => true]);

        self::assertSame(0, $presented['needsLook']);
        self::assertSame([0, 1], [$presented['totals']['count'], $presented['installing']], 'A row its run is installing waits for nobody, and the page still lists it.');
        self::assertSame([[], []], [$presented['pills'], $presented['runs']]);
        self::assertSame([[], 0], [$presented['rows'], $presented['pagination']['total']], 'The list and the pager hold the rows that wait, so each number stands over its own rows.');
        self::assertTrue($presented['installingRows'][0]['installing']);
        self::assertTrue($presented['installingRows'][0]['accepting'], 'Accept is off while the run installs the row.');
        self::assertNull($presented['installingRows'][0]['reviewReason']);
        self::assertContains(['text' => 'Installing', 'kind' => 'installing'], $presented['installingRows'][0]['tags']);
        self::assertNotContains(['text' => 'Needs a look', 'kind' => 'warn'], $presented['installingRows'][0]['tags']);
        $needsLook = $this->present($this->presenter(), [$installing], [], [], new StagedFilesQuery(task: StagedFilesQuery::NEEDS_LOOK), [1 => true]);
        self::assertSame([[], []], [$needsLook['rows'], $needsLook['installingRows']]);

        $stopped = $this->present($this->presenter(), [$installing], [])['rows'][0];
        self::assertFalse($stopped['installing'], 'A row whose run has ended needs a look.');
        self::assertContains(['text' => 'Needs a look', 'kind' => 'warn'], $stopped['tags']);
    }

    public function testARowAnAcceptRunCoversIsMarkedAsBeingAccepted(): void
    {
        $rows = $this->present($this->presenter(), [
            $this->row(1, 12, TaskKeys::of(ConvertToMp4::class), 100, 90),
            $this->row(2, 12, TaskKeys::of(ConvertToMp4::class), 100, 90),
        ], [], [2 => true])['rows'];

        self::assertSame([2 => true, 1 => false], array_column($rows, 'accepting', 'id'));
    }

    /** A filter narrows the rows, while the totals, the pills and the run menu still cover every row. */
    public function testAFilterNarrowsTheRowsButNotTheTotalsPillsOrRuns(): void
    {
        $unsure = new StagedOutput(
            id: 2,
            jobId: 13,
            taskKey: TaskKeys::of(SplitMultiEpisodeFile::class),
            mediaFileId: 42,
            sourcePath: '/tv/Other/b.mkv',
            sourceSize: 100,
            sourceMtime: 1,
            files: [],
            bytes: 99,
            stagedAt: '2026-09-24 10:00:00',
            reviewReason: 'Check the cut',
        );
        $rows = [
            $this->row(1, 12, TaskKeys::of(SplitMultiEpisodeFile::class), 100, 90),
            $unsure,
            $this->row(3, 12, TaskKeys::of(ConvertToMp4::class), 100, 90),
        ];
        $ids = fn(StagedFilesQuery $query): array => array_column($this->present($this->presenter(), $rows, [], [], $query)['rows'], 'id');

        self::assertSame([2, 1], $ids(new StagedFilesQuery(task: TaskKeys::of(SplitMultiEpisodeFile::class))));
        self::assertSame([2], $ids(new StagedFilesQuery(task: StagedFilesQuery::NEEDS_LOOK)));
        self::assertSame([3, 1], $ids(new StagedFilesQuery(job: 12)));
        self::assertSame([3, 1], $ids(new StagedFilesQuery(search: 'S01E02')), 'an output name matches');
        self::assertSame([3, 1], $ids(new StagedFilesQuery(search: 's01e01-e02.mkv show s01e01')), 'the names are searched as one text, as before');
        self::assertSame([], $ids(new StagedFilesQuery(search: 'season 01')), 'a folder name does not match');
        self::assertSame([], $ids(new StagedFilesQuery(search: 'e01-e02.mkv x')));

        $model = $this->present($this->presenter(), $rows, [], [], new StagedFilesQuery(task: TaskKeys::of(ConvertToMp4::class), job: 12, search: ' Show '));
        self::assertSame(3, $model['totals']['count']);
        self::assertCount(2, $model['pills']);
        self::assertCount(2, $model['runs']);
        self::assertSame(['task' => TaskKeys::of(ConvertToMp4::class), 'job' => 12, 'search' => 'show', 'runLabel' => TaskKeys::of(ConvertToMp4::class) . ' (Task #12)'], $model['filter']);
        self::assertSame(1, $model['pagination']['total']);
    }

    /** A page is a slice of the matching rows, and a page past the end shows the last one. */
    public function testAPageIsASliceAndAPagePastTheEndIsTheLast(): void
    {
        $rows = array_map(fn(int $id): StagedOutput => $this->row($id, 12, TaskKeys::of(ConvertToMp4::class), 100, 90), range(1, 60));

        $second = $this->present($this->presenter(), $rows, [], [], new StagedFilesQuery(page: 2, pageSize: 25));
        self::assertSame(range(35, 11), array_column($second['rows'], 'id'), 'rows staged at one time stay newest first');
        self::assertSame(['page' => 2, 'pageSize' => 25, 'total' => 60, 'totalPages' => 3, 'rangeStart' => 26, 'rangeEnd' => 50], $second['pagination']);

        $past = $this->present($this->presenter(), $rows, [], [], new StagedFilesQuery(page: 9, pageSize: 25));
        self::assertSame(3, $past['pagination']['page']);
        self::assertSame(range(10, 1), array_column($past['rows'], 'id'));

        $none = $this->present($this->presenter(), $rows, [], [], new StagedFilesQuery(search: 'nothing'));
        self::assertSame(['page' => 1, 'pageSize' => SettingsRegistry::STAGED_FILES_PAGE_SIZE_DEFAULT, 'total' => 0, 'totalPages' => 1, 'rangeStart' => 0, 'rangeEnd' => 0], $none['pagination']);
    }

    /** Each column sorts both ways, and the sort comes before the page is sliced. */
    public function testTheRowsSortByTheChosenColumnBeforeTheyArePaged(): void
    {
        $rows = [
            $this->named(1, 'b.mkv', 300, 150, '2026-09-24 10:00:03'),
            $this->named(2, 'a10.mkv', 100, 90, '2026-09-24 10:00:01'),
            $this->named(3, 'a9.mkv', 200, 200, '2026-09-24 10:00:02'),
        ];
        $ids = fn(StagedFilesQuery $query): array => array_column($this->present($this->presenter(), $rows, [], [], $query)['rows'], 'id');

        self::assertSame([1, 3, 2], $ids(new StagedFilesQuery()), 'the default is the newest first');
        self::assertSame([2, 3, 1], $ids(new StagedFilesQuery(sort: 'date', direction: 'asc')));
        self::assertSame([3, 2, 1], $ids(new StagedFilesQuery(sort: 'file')), 'names sort naturally, a9 before a10');
        self::assertSame([1, 2, 3], $ids(new StagedFilesQuery(sort: 'file', direction: 'desc')));
        self::assertSame([1, 3, 2], $ids(new StagedFilesQuery(sort: 'size')), 'the largest original first');
        self::assertSame([1, 2, 3], $ids(new StagedFilesQuery(sort: 'percent')), 'the output that shrank the most first');

        $many = array_map(fn(int $id): StagedOutput => $this->named($id, 'e' . $id . '.mkv', $id * 100, 50, '2026-09-24 10:00:00'), range(1, 12));
        $second = $this->present($this->presenter(), $many, [], [], new StagedFilesQuery(page: 2, pageSize: 10, sort: 'size'))['rows'];
        self::assertSame([2, 1], array_column($second, 'id'), 'the second page holds the two smallest originals');
    }

    /** Each header's click asks for the other direction on the sorted column, and only a sort away from the default shows an arrow. */
    public function testEachHeaderStatesItsNextDirectionAndItsArrow(): void
    {
        $sort = fn(StagedFilesQuery $query): array => $this->present($this->presenter(), [$this->row(1, 12, TaskKeys::of(ConvertToMp4::class), 100, 90)], [], [], $query)['sort'];

        $default = $sort(new StagedFilesQuery());
        self::assertSame(['date', 'desc'], [$default['column'], $default['direction']]);
        self::assertSame(['next' => 'asc', 'arrow' => '', 'aria' => 'descending'], $default['headers']['date']);
        self::assertSame(['next' => 'asc', 'arrow' => '', 'aria' => 'none'], $default['headers']['file']);
        self::assertSame(['next' => 'desc', 'arrow' => '', 'aria' => 'none'], $default['headers']['size']);
        self::assertSame(['next' => 'asc', 'arrow' => '', 'aria' => 'none'], $default['headers']['percent']);

        $byFile = $sort(new StagedFilesQuery(sort: 'file'));
        self::assertSame(['next' => 'desc', 'arrow' => 'asc', 'aria' => 'ascending'], $byFile['headers']['file']);
        self::assertSame(['next' => 'desc', 'arrow' => '', 'aria' => 'none'], $byFile['headers']['date']);

        self::assertSame('asc', $sort(new StagedFilesQuery(sort: 'date', direction: 'asc'))['headers']['date']['arrow']);
        $unknown = $sort(new StagedFilesQuery(sort: 'name', direction: 'up'));
        self::assertSame(['date', 'desc'], [$unknown['column'], $unknown['direction']], 'an unknown sort is the default');
    }

    public function testAPageSizeThePageDoesNotOfferFallsBackToTheDefault(): void
    {
        self::assertSame(SettingsRegistry::STAGED_FILES_PAGE_SIZE_DEFAULT, (new StagedFilesQuery(pageSize: 37))->pageSize);
        self::assertSame(100, (new StagedFilesQuery(pageSize: 100))->pageSize);
        self::assertSame(1, (new StagedFilesQuery(page: -4))->page);
    }

    public function testARowCarriesTheOriginalsWholePathForItsTooltip(): void
    {
        $presented = $this->present($this->presenter(), [$this->row(1, 12, TaskKeys::of(ConvertToMp4::class), 100, 90)], [])['rows'][0];

        self::assertSame('Show S01E01-E02.mkv', $presented['fileName']);
        self::assertSame(PathNormalizer::forDisplay('/tv/Show/Season 01/Show S01E01-E02.mkv'), $presented['path']);
    }

    /**
     * A split whose stopped install sent the original to the trash names the entry its Play
     * reads, and a split whose original is still at its path names none, so Play opens the
     * library file.
     */
    public function testARowSaysWhereItsOriginalPlaysFromWhenAStoppedSplitTrashedIt(): void
    {
        $folder = $this->createTemporaryDirectory('staged-original');
        mkdir($folder . '/trash');
        $source = $folder . '/Show S01E01-E02.mkv';
        file_put_contents($folder . '/trash/Show S01E01-E02.mkv', 'original bytes');
        $files = [
            new StagedFile($folder . '/.tmp/p1.mkv', $folder . '/Show S01E01.mkv', StagedFileRole::Part, OutputKind::AddIndependent, 0.0, 1351.0),
            new StagedFile($folder . '/.tmp/p2.mkv', $folder . '/Show S01E02.mkv', StagedFileRole::Part, OutputKind::AddIndependent, 1351.0, 1349.0),
            new StagedFile($source, $folder . '/trash/Show S01E01-E02.mkv', StagedFileRole::Archive, OutputKind::Trash),
        ];
        $row = new StagedOutput(1, 12, TaskKeys::of(SplitMultiEpisodeFile::class), 41, $source, 14, 1, $files, 16, '2026-09-24 10:00:00');
        self::assertSame(2, $this->present($this->presenter(), [$row], [])['rows'][0]['originalInTrash']);

        file_put_contents($source, 'original bytes');
        self::assertNull($this->present($this->presenter(), [$row], [])['rows'][0]['originalInTrash']);
    }

    public function testSizesReadAsThePageShowsThem(): void
    {
        $bytes = new ByteFormatter();

        self::assertSame('−645 MB', StagedFilesPresenter::signed($bytes, -645 * 1024 ** 2));
        self::assertSame('−1.86 GB', StagedFilesPresenter::signed($bytes, (int) (-1.86 * 1024 ** 3)));
        self::assertSame('—', StagedFilesPresenter::percent(10, 0));
    }

    private function row(int $id, int $jobId, string $taskKey, int $sourceSize, int $bytes): StagedOutput
    {
        return new StagedOutput(
            id: $id,
            jobId: $jobId,
            taskKey: $taskKey,
            mediaFileId: 40 + $id,
            sourcePath: '/tv/Show/Season 01/Show S01E01-E02.mkv',
            sourceSize: $sourceSize,
            sourceMtime: 1,
            files: [
                new StagedFile('/tv/Show/Season 01/.tmp/p1.mkv', '/tv/Show/Season 01/Show S01E01.mkv', StagedFileRole::Part, OutputKind::AddIndependent, 0.0, 1351.0),
                new StagedFile('/tv/Show/Season 01/.tmp/p2.mkv', '/tv/Show/Season 01/Show S01E02.mkv', StagedFileRole::Part, OutputKind::AddIndependent, 1351.0, 1349.0),
                new StagedFile('/tv/Show/Season 01/Show S01E01-E02.mkv', '/trash/Show S01E01-E02.mkv', StagedFileRole::Archive, OutputKind::Trash),
            ],
            bytes: $bytes,
            stagedAt: '2026-09-24 10:00:00',
        );
    }

    private function named(int $id, string $name, int $sourceSize, int $bytes, string $stagedAt): StagedOutput
    {
        return new StagedOutput(
            id: $id,
            jobId: 12,
            taskKey: TaskKeys::of(ConvertToMp4::class),
            mediaFileId: 40 + $id,
            sourcePath: '/tv/Show/' . $name,
            sourceSize: $sourceSize,
            sourceMtime: 1,
            // A conversion's new version takes the original's place, so the original counts as replaced.
            files: [new StagedFile('/tv/Show/.tmp/' . $name, '/tv/Show/' . $name, StagedFileRole::Replacement)],
            bytes: $bytes,
            stagedAt: $stagedAt,
        );
    }

    /**
     * The page the presenter draws from `$rows` held in a table, read as the controller reads it:
     * the sums of every row and the page `$query` asks for.
     *
     * @param list<StagedOutput> $rows
     * @param array<int, TaskJob> $jobs
     * @param array<int, true> $accepted
     * @param array<int, true> $installing
     * @return WholePageView
     */
    private function present(StagedFilesPresenter $presenter, array $rows, array $jobs = [], array $accepted = [], StagedFilesQuery $query = new StagedFilesQuery(), array $installing = []): array
    {
        $table = self::tableHolding($rows);
        $summary = self::assertSucceeded($table->waitingSummary($installing));
        $page = self::assertSucceeded($table->waitingPage($query->filter(), $query->sort->order(), $query->descending, $query->page, $query->pageSize, $installing));

        return self::whole($presenter->present($summary, $page, $jobs, $accepted, $query, $installing));
    }

    /**
     * The page as the presenter drew it from whole rows, which a page read without the rows it
     * already shows always is, so no row of it stands in for one the page keeps.
     *
     * @param StagedPageView $view
     * @return WholePageView
     */
    private static function whole(array $view): array
    {
        return [...$view, 'rows' => self::wholeRows($view['rows']), 'installingRows' => self::wholeRows($view['installingRows'])];
    }

    /**
     * @param list<StagedRowView|StagedStandInView> $rows
     * @return list<StagedRowView>
     */
    private static function wholeRows(array $rows): array
    {
        $kept = [];
        foreach ($rows as $row) {
            if (isset($row['standIn'])) {
                self::fail('A page read without the rows it shows holds no stand-in, but row ' . $row['id'] . ' is one.');
            }
            $kept[] = $row;
        }

        return $kept;
    }

    private function presenter(): StagedFilesPresenter
    {
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('get')->willReturn(null);

        return new StagedFilesPresenter($registry, new ByteFormatter(), \Tests\Support\Files\ProbeGuardFactory::probesEverything(), self::createStub(TrashPathProvider::class));
    }

    /**
     * An output that waits on a drive the guard has given up on is not asked about, so its size
     * is not known, and the row says the drive does not answer rather than that the file is
     * missing, because the file is there, and it offers no preview, which would wait on the drive.
     */
    public function testAnOutputOnADriveThatDoesNotAnswerIsNotMissing(): void
    {
        $folder = PathNormalizer::normalize($this->createTemporaryDirectory('staged-silent'));
        file_put_contents($folder . '/a.1.mkv', str_repeat('x', 2048));
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('get')->willReturn(null);
        $row = new StagedOutput(1, 12, 'convert', 41, $folder . '/a.mkv', 100, 1, [
            new StagedFile($folder . '/a.1.mkv', $folder . '/a.mkv', StagedFileRole::Replacement),
        ], 2048, '2026-09-24 10:00:00');

        $silent = new StagedFilesPresenter($registry, new ByteFormatter(), \Tests\Support\Files\ProbeGuardFactory::skipping($folder), self::createStub(TrashPathProvider::class));
        $unanswered = $this->present($silent, [$row], [])['rows'][0]['outputs'][0];
        self::assertSame(['Drive not answering', false, false], [$unanswered['size'], $unanswered['missing'], $unanswered['answered'] ?? null]);

        $answering = new StagedFilesPresenter($registry, new ByteFormatter(), \Tests\Support\Files\ProbeGuardFactory::probesEverything(), self::createStub(TrashPathProvider::class));
        $answered = $this->present($answering, [$row], [])['rows'][0]['outputs'][0];
        self::assertSame(['2.00 KB', false, true], [$answered['size'], $answered['missing'], $answered['answered'] ?? null]);
    }

    /**
     * The page asks the disk about every output it shows in one list of questions, so a share is
     * asked once a read, rather than once for each of 500 rows with the guard's work around each,
     * and each row still shows its own output's size or that it is missing.
     */
    public function testThePageAsksAboutEveryOutputAtOnceAndEachRowKeepsItsAnswer(): void
    {
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();
        $guard = new \App\Core\Files\UnreachableRootGuard(new \Tests\Support\Logging\SpyLogger(), new \Tests\Support\Clock\SettableMonotonicClock(), $disk, new \App\Core\Files\MountTable(sys_get_temp_dir() . '/tabularr-no-such-mounts-file'));
        $rows = [];
        foreach ([1, 2, 3] as $id) {
            $temp = '//nas/media/Show/.tmp/' . $id . '.mkv';
            $disk->answers[\App\Core\Process\WindowsLongPath::forPhp($temp)] = $id === 2 ? false : ['type' => 'file', 'size' => 1024 * $id, 'mtime' => 1];
            $rows[] = new StagedOutput($id, 12, 'convert', 40 + $id, '//nas/media/Show/' . $id . '.mkv', 4096, 1, [
                new StagedFile($temp, '//nas/media/Show/' . $id . '.mkv', StagedFileRole::Replacement),
            ], 1024, '2026-09-24 10:00:0' . $id);
        }
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('get')->willReturn(null);

        $model = $this->present(new StagedFilesPresenter($registry, new ByteFormatter(), $guard, self::createStub(TrashPathProvider::class)), $rows, []);

        self::assertSame(['//nas/media'], $disk->asked);
        self::assertSame(
            [[3, '3.00 KB'], [2, 'Missing'], [1, '1.00 KB']],
            array_map(static fn(array $row): array => [$row['id'], $row['outputs'][0]['size']], $model['rows']),
        );
    }

    public function testCompleteRowsKeepMetadataSizeAndEveryTimelineSegment(): void
    {
        $bytes = new ByteFormatter();
        $definition = self::createStub(\App\Tasks\Execution\Models\TaskDefinition::class);
        $definition->method('getLabel')->willReturn('Split episodes');
        $definition->method('getIcon')->willReturn('fa-film');
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('get')->willReturn($definition);
        $presenter = new StagedFilesPresenter($registry, $bytes, \Tests\Support\Files\ProbeGuardFactory::probesEverything(), self::createStub(TrashPathProvider::class));
        $probe = new \App\Tasks\Staging\StagedOutputProbe(durationSeconds: 99.0);
        $row = new StagedOutput(8, 12, 'split', 48, '/tv/Épisode.MKV', 3000, 1, [
            new StagedFile('/missing/archive', '/trash/old.mkv', StagedFileRole::Archive, OutputKind::Trash),
            new StagedFile('/missing/one', '/tv/s01e01.MKV', StagedFileRole::Part, OutputKind::AddIndependent, 0.0, 1.0, $probe),
            new StagedFile('/missing/two', '/tv/s01e02.MKV', StagedFileRole::Part, OutputKind::AddIndependent, 1.0, 2.0),
            new StagedFile('/missing/three', '/tv/last.MKV', StagedFileRole::Part, OutputKind::AddIndependent, 3.0, 4.0),
        ], 1000, '2026-10-01 10:00:00', reviewReason: 'Check the cut.');
        $model = $this->present($presenter, [$row], [], [8 => true], new StagedFilesQuery(search: ' ÉPISODE '));
        self::assertSame(['count' => 1, 'originals' => '2.93 KB', 'outputs' => '1,000 B', 'change' => '−2 KB, 33%', 'state' => 'smaller', 'replaces' => true, 'added' => ''], $model['totals']);
        self::assertSame(1, $model['needsLook']);
        self::assertSame(1, $model['runs'][0]['count']);
        self::assertSame('All runs', $model['filter']['runLabel']);
        $view = $model['rows'][0];
        self::assertSame([8, 12, 'split', 'Split episodes', '2026-10-01 10:00:00', 48, 'mkv', 3000, 1000, true, true], [$view['id'], $view['jobId'], $view['taskKey'], $view['taskLabel'], $view['stagedAt'], $view['mediaFileId'], $view['extension'], $view['originalBytes'], $view['outputBytes'], $view['hasChanges'], $view['accepting']]);
        self::assertSame(['added' => false, 'changed' => true, 'original' => '2.93 KB', 'output' => '1,000 B', 'percent' => '33%', 'diff' => '−2 KB', 'state' => 'smaller', 'fill' => 33.3, 'tip' => ''], $view['size']);
        self::assertSame('Install the output over its original', $view['acceptTip']);
        self::assertSame([['text' => '3 parts', 'kind' => 'split'], ['text' => 'Needs a look', 'kind' => 'warn']], $view['tags']);
        self::assertSame([1, 2, 3], array_column($view['outputs'], 'index'));
        self::assertSame([true, true, true], array_column($view['outputs'], 'isPart'));
        self::assertSame(['mkv', 'mkv', 'mkv'], array_column($view['outputs'], 'extension'));
        self::assertSame([0.0, 1.0, 3.0], array_column($view['outputs'], 'startSeconds'));
        self::assertSame([1.0, 2.0, 4.0], array_column($view['outputs'], 'lengthSeconds'));
        self::assertSame([true, true, true], array_column($view['outputs'], 'missing'));
        self::assertSame([
            ['at' => '0:00.0', 'share' => 0.0, 'width' => 14.29, 'label' => 'Part 1 (S01E01)'],
            ['at' => '0:01.0', 'share' => 14.29, 'width' => 28.57, 'label' => 'Part 2 (S01E02)'],
            ['at' => '0:03.0', 'share' => 42.86, 'width' => 57.14, 'label' => 'Part 3'],
        ], $view['cuts']);
        self::assertSame(1, (new StagedFilesQuery())->page);
        $empty = [$this->named(1, 'empty1', 0, 1, ''), $this->named(2, 'empty2', 0, 2, ''), $this->named(3, 'full', 100, 50, '')];
        $byPercent = fn(string $direction): array => array_column($this->present($this->presenter(), $empty, [], [], new StagedFilesQuery(sort: 'percent', direction: $direction))['rows'], 'id');
        self::assertSame([3, 2, 1], $byPercent('asc'), 'an original of no size has no percentage and sorts after every one');
        self::assertSame([2, 1, 3], $byPercent('desc'));
    }

    /**
     * A split whose run stopped while it installed the parts has parts already at their final
     * names, so the row says they are in the folder rather than missing, and offers no play
     * button, which plays a file from its temp. A part at neither path is missing.
     */
    public function testAPartAlreadyInTheFolderIsSaidToBeThereNotMissing(): void
    {
        $dir = $this->createTemporaryDirectory('staged-presenter-placed');
        file_put_contents($dir . '/Show - S01E01.mkv', 'episode 1');
        $row = new StagedOutput(1, 12, 'split', 41, $dir . '/Show - S01E01-E02.mkv', 1000, 1, [
            new StagedFile($dir . '/.tmp/part1.mkv', $dir . '/Show - S01E01.mkv', StagedFileRole::Part, OutputKind::AddIndependent, 0.0, 1.0),
            new StagedFile($dir . '/.tmp/part2.mkv', $dir . '/Show - S01E02.mkv', StagedFileRole::Part, OutputKind::AddIndependent, 1.0, 1.0),
        ], 18, '');

        $outputs = $this->present($this->presenter(), [$row], [])['rows'][0]['outputs'];

        self::assertSame(
            [['In the folder', false, true], ['Missing', true, false]],
            array_map(static fn(array $output): array => [$output['size'], $output['missing'], $output['placed']], $outputs),
        );
    }

    public function testEmptyAndSingleOutputsHaveNoSplitOrChangesUntilEvidenceExists(): void
    {
        $presenter = $this->presenter();
        $empty = $this->present($presenter, [$this->named(1, 'empty.mkv', 0, 10, '')], [])['rows'][0];
        self::assertFalse($empty['hasChanges']);
        self::assertSame(100.0, $empty['size']['fill']);
        $part = new StagedFile('/missing/one', '/tv/one.mkv', StagedFileRole::Part, OutputKind::AddIndependent, null, null);
        $replacement = new StagedFile('/missing/two', '/tv/two.mkv', StagedFileRole::Replacement);
        foreach ([$part, $replacement] as $file) {
            $row = new StagedOutput(1, 12, 'task', 41, '/tv/a.mkv', 1000, 1, [$file], 600, '');
            $view = $this->present($presenter, [$row], [])['rows'][0];
            self::assertFalse($view['isSplit']);
            self::assertFalse($view['hasChanges']);
            self::assertSame([], $view['cuts']);
            self::assertSame([], $view['tags']);
            self::assertSame($file === $part, $view['outputs'][0]['isPart']);
        }
        $row = new StagedOutput(1, 12, 'task', 41, '/tv/a.srt', 1000, 1, [new StagedFile('/missing/a', '/tv/a.srt', StagedFileRole::InPlace)], 600, '');
        self::assertTrue($this->present($presenter, [$row], [])['rows'][0]['hasChanges']);
        $row = new StagedOutput(1, 12, 'task', 41, '/tv/a.mkv', 1000, 1, [$part, $part], 600, '');
        self::assertSame([], $this->present($presenter, [$row], [])['rows'][0]['cuts']);
    }

    public function testSizeThresholdsAndRoundingKeepTheirBoundaryValues(): void
    {
        foreach ([[0, 0, 'same'], [10, 0, 'same'], [995, 1000, 'same'], [1005, 1000, 'same'], [994, 1000, 'smaller'], [1006, 1000, 'larger']] as [$output, $original, $state]) {
            self::assertSame($state, StagedFilesPresenter::sizeState($output, $original));
        }
        self::assertSame('34%', StagedFilesPresenter::percent(336, 1000));
        self::assertSame('33%', StagedFilesPresenter::percent(334, 1000));
        $bytes = new ByteFormatter();
        self::assertSame('+0 B', StagedFilesPresenter::signed($bytes, 0));
        self::assertSame('+1,024 MB', StagedFilesPresenter::signed($bytes, 1024 ** 3 - 1));
        self::assertSame('+1.00 GB', StagedFilesPresenter::signed($bytes, 1024 ** 3));
    }

    /**
     * The bar and the percentage show only on a row whose size changed by more than 1 percent,
     * which the exact sizes decide, because 98.6% rounds to 99% and 101.4% to 101%. An original of
     * no size has no percentage, and a row that only adds a file has no original to compare with.
     */
    public function testARowShowsItsShareOnlyWhenItsSizeChangedByMoreThanOnePercent(): void
    {
        foreach ([
            [1_000_000, 990_000, false], [1_000_000, 989_999, true], [1_000_000, 1_010_000, false], [1_000_000, 1_010_001, true],
            [1_000_000, 1_000_000, false], [1_000_000, 500_000, true], [0, 500, false],
            [3_000_000_000_000, 2_970_000_000_000, false], [3_000_000_000_000, 2_969_999_999_999, true],
        ] as [$original, $output, $changed]) {
            $size = $this->present($this->presenter(), [$this->named(1, 'a.mkv', $original, $output, '2026-09-24 10:00:00')], [])['rows'][0]['size'];
            self::assertSame($changed, $size['changed'], $original . ' to ' . $output);
        }
        $added = new StagedOutput(1, 12, TaskKeys::of(ConvertToMp4::class), 41, '/tv/Show/a.mkv', 3_580_000_000, 1, [
            new StagedFile('/tv/Show/.tmp/a.1a2b3c4d.srt', '/tv/Show/a.en.srt', StagedFileRole::Beside),
        ], 71_014, '2026-09-24 10:00:00');
        self::assertFalse($this->present($this->presenter(), [$added], [])['rows'][0]['size']['changed']);
    }

    public function testReportTagNounsAgreeWithTheirCounts(): void
    {
        foreach (['Tracks' => 'track', 'Languages' => 'language', 'Parts' => 'part', 'Outputs' => 'output', 'Rules' => 'rule', 'Subtitles' => 'subtitle'] as $label => $singular) {
            foreach ([0, 1, 2] as $count) {
                $items = array_fill(0, $count, ['text' => 'AAC']);
                $report = new FileReport('Changed', [FileReportDetail::tags($label, $items, FileReportTagTone::Removed)]);
                $row = new StagedOutput(1, 12, 'edit', 41, '/missing/input', 100, 1, [], 90, '', $report);
                $noun = $count === 1 ? $singular : strtolower($label);

                self::assertSame([['text' => $count . ' ' . $noun, 'kind' => '']], $this->present($this->presenter(), [$row], [])['rows'][0]['tags']);
            }
        }
        $report = new FileReport('Changed', [FileReportDetail::tags('Replaced', [['text' => 'AAC']], FileReportTagTone::Changed)]);
        $row = new StagedOutput(1, 12, 'edit', 41, '/missing/input', 100, 1, [], 90, '', $report);
        self::assertSame([['text' => '1 replaced', 'kind' => '']], $this->present($this->presenter(), [$row], [])['rows'][0]['tags']);
    }

    /**
     * A part's subtitle goes under the part whose name it carries, the longer name winning when
     * two fit, a Windows path keeps its separator in the path from the part's folder, and a
     * subtitle no part claims stays a row of its own.
     */
    public function testEachPartSubtitleGoesUnderThePartItWasCutFor(): void
    {
        $row = new StagedOutput(1, 12, 'split', 41, 'D:/tv/Show S01E1-E2.mkv', 1000, 1, [
            new StagedFile('D:/tv/.tmp/a.mkv', 'D:/tv/Show S01E1.mkv', StagedFileRole::Part, OutputKind::AddIndependent, 0.0, 10.0),
            new StagedFile('D:/tv/.tmp/b.mkv', 'D:/tv/Show S01E1.5.mkv', StagedFileRole::Part, OutputKind::AddIndependent, 10.0, 10.0),
            new StagedFile('D:/tv/.tmp/a.srt', 'D:/tv/Show S01E1.en.srt', StagedFileRole::PartSidecar, OutputKind::AddIndependent),
            new StagedFile('D:/tv/.tmp/b.srt', 'D:/tv/Show S01E1.5.en.srt', StagedFileRole::PartSidecar, OutputKind::AddIndependent),
            new StagedFile('D:/tv/.tmp/b.sup', 'D:/tv/Subs/Show S01E1.5/2_English.sup', StagedFileRole::PartSidecar, OutputKind::AddIndependent),
            new StagedFile('D:/tv/.tmp/c.srt', 'D:/elsewhere/Other.srt', StagedFileRole::PartSidecar, OutputKind::AddIndependent),
        ], 90, '');

        $outputs = $this->present($this->presenter(), [$row], [])['rows'][0]['outputs'];

        self::assertSame(['Show S01E1.mkv', 'Show S01E1.5.mkv', 'Other.srt'], array_column($outputs, 'name'));
        self::assertSame(['Show S01E1.en.srt'], array_column($outputs[0]['subtitles'], 'name'));
        self::assertSame(['Show S01E1.5.en.srt', 'Subs\Show S01E1.5\2_English.sup'], array_column($outputs[1]['subtitles'], 'name'));
        self::assertSame('D:\tv\Subs\Show S01E1.5\2_English.sup', $outputs[1]['subtitles'][1]['path']);
        self::assertSame([], $outputs[2]['subtitles']);
    }

    /**
     * A Remove ASS Tags from SRT Files output showed "2 translated to srt", the run's "Translated to
     * SRT" detail cut to a count and set in small letters, so it says what the count counts. The
     * count is of the tags, which each kind's item counts, so an italic line's two tags are two.
     */
    public function testARemoveAssTagsOutputSaysHowManyAssTagsItTranslated(): void
    {
        foreach ([[[['text' => '\\b: 3'], ['text' => '\\i: 1']], '4 ASS tags translated to SRT formatting'], [[['text' => '\\i: 2']], '2 ASS tags translated to SRT formatting'], [[['text' => '\\b: 1']], '1 ASS tag translated to SRT formatting'], [[['text' => '\\i: 1,204']], '1,204 ASS tags translated to SRT formatting']] as [$items, $chip]) {
            $report = new FileReport('Removed ASS tags', [FileReportDetail::tags('Translated to SRT', $items, FileReportTagTone::Changed)]);
            $row = new StagedOutput(1, 12, 'remove_ass_tags', 41, '/tv/Movie.en.srt', 1000, 1, [new StagedFile('/tv/.tmp/a.srt', '/tv/Movie.en.srt', StagedFileRole::InPlace)], 3, '', $report);

            self::assertSame([['text' => $chip, 'kind' => '']], $this->present($this->presenter(), [$row], [])['rows'][0]['tags']);
        }
    }

    public function testPresentFilesUseProbeLengthsAndReportTagsWithoutSplitting(): void
    {
        $dir = $this->createTemporaryDirectory('staged-presenter-output');
        $path = $dir . '/present.srt';
        file_put_contents($path, 'abc');
        $report = new FileReport('Summary', [FileReportDetail::tags('Languages', [['text' => 'French'], ['text' => 'German']], FileReportTagTone::Fact), FileReportDetail::tags('Tracks', [['text' => 'AAC']], FileReportTagTone::Removed), FileReportDetail::text('No tag')]);
        $probe = new \App\Tasks\Staging\StagedOutputProbe(durationSeconds: 5.5);
        $row = new StagedOutput(1, 12, 'fix', 41, '/tv/input.MKV', 1000, 1, [new StagedFile($path, '/tv/final.SRT', StagedFileRole::InPlace, probe: $probe)], 3, '', $report, 'Review');
        $view = $this->present($this->presenter(), [$row], [], [], new StagedFilesQuery(job: 12))['rows'][0];
        self::assertSame([['text' => '2 languages', 'kind' => ''], ['text' => '1 track', 'kind' => ''], ['text' => 'Needs a look', 'kind' => 'warn']], $view['tags']);
        self::assertTrue($view['hasChanges']);
        self::assertFalse($view['isSplit']);
        self::assertSame([
            'index' => 0, 'name' => 'final.SRT', 'path' => PathNormalizer::forDisplay('/tv/final.SRT'),
            'copyPath' => PathNormalizer::forDisplay($path), 'copyTip' => 'Copy the full path where the file waits now. Accept installs it at ' . PathNormalizer::forDisplay('/tv/final.SRT') . '.',
            'copyLabel' => 'Copy the full path where final.SRT waits now',
            'extension' => 'srt', 'isPart' => false, 'startSeconds' => null, 'lengthSeconds' => 5.5, 'start' => '', 'length' => '0:05', 'size' => '3 B', 'missing' => false, 'answered' => true, 'placed' => false, 'editCues' => false, 'checkSpelling' => false, 'cues' => '', 'cuesNote' => '', 'subtitles' => [],
        ], $view['outputs'][0]);
        $noDetails = new StagedOutput(2, 12, 'fix', 42, '/tv/input', 1, 1, [], 1, '', new FileReport(''));
        self::assertSame([], $this->present($this->presenter(), [$noDetails], [])['rows'][0]['tags']);
        $summary = new StagedOutput(2, 12, 'fix', 42, '/tv/input', 1, 1, [], 1, '', new FileReport('Changed'));
        self::assertSame([['text' => 'Changed', 'kind' => '']], $this->present($this->presenter(), [$summary], [])['rows'][0]['tags']);
    }
}
