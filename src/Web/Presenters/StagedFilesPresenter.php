<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Files\DiskOps;
use App\Core\Files\FileExtension;
use App\Core\Files\FileTypeService;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Rename\SidecarFiles;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\OutputCues;
use App\Tasks\Batch\Results\ReportFormatNames;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Contracts\TaskModel;
use App\Tasks\Execution\EditorAdjustment;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Staging\SplitOriginalInTrash;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputInstaller;
use App\Tasks\Staging\WaitingRowsSummary;
use App\Tasks\Staging\WaitWhenUnsureSentence;
use App\Tasks\User\Subtitles\AssSrtReport;
use App\Web\Config\Icon;

/**
 * The Staged Files page's view model: its totals, the task pills, the run menu, and one row
 * per original waiting for a decision on the page a {@see StagedFilesQuery} asks for. A row
 * whose task was unsure of its output carries the reason, and the Needs a look pill counts
 * those rows. A row whose own run is putting its output in place right now reads Installing and
 * takes no decision until its run ends, so the page lists it apart from the rows that wait, and no
 * count or pager holds it. The totals,
 * pills and runs cover every waiting row, from a {@see WaitingRowsSummary} the database sums, and only the
 * page's rows are read and presented, because presenting one reads its outputs' sizes from disk.
 *
 * Every row carries what its Outputs panel shows, because that comes from the row itself. A
 * split's part lists the subtitle pieces cut for it, and the row names each subtitle file that
 * goes to the trash whole because no part gets a piece of it.
 * The Changes panel needs the original's MediaInfo and is built on demand by
 * {@see StagedChangesPresenter}.
 *
 * @phpstan-type StagedSubtitleView array{name: string, path: string, copyPath: string, copyTip: string, copyLabel: string, size: string, missing: bool}
 * @phpstan-type StagedOutputView array{index: int, name: string, path: string, copyPath: string, copyTip: string, copyLabel: string, extension: string, isPart: bool, startSeconds: float|null, lengthSeconds: float|null, start: string, length: string, size: string, missing: bool, answered: bool, placed: bool, editCues: bool, checkSpelling: bool, cues: string, cuesNote: string, subtitles: list<StagedSubtitleView>}
 * @phpstan-type StagedRowView array{id: int, jobId: int, taskKey: string, taskLabel: string, stagedAt: string, mediaFileId: int, fileName: string, path: string, extension: string, tags: list<array{text: string, kind: string}>, isSplit: bool, originalBytes: int, outputBytes: int, size: array{added: bool, changed: bool, original: string, output: string, percent: string, diff: string, state: string, fill: float, tip: string}, acceptTip: string, outputs: list<StagedOutputView>, subtitleOutputs: list<array{name: string, format: string, viewUrl: string, compareUrl: string, editFileId: int, editStagedId: int, editTrack: int, checkSpelling: bool, cues: string, cuesNote: string}>, hasCues: bool, cuts: list<array{at: string, share: float, width: float, label: string}>, subtitlesTrashedWhole: list<string>, hasChanges: bool, reviewReason: string|null, reasonOnChip: bool, notes: list<string>, accepting: bool, installing: bool, trashed: bool, originalInTrash: int|null, adjustments: list<array{label: string, tip: string, kind: string, editor: string, item: string}>, rerunnable: bool}
 * @phpstan-type StagedStandInView array{id: int, standIn: true, accepting: bool}
 * @phpstan-type StagedPageView array{
 *     totals: array{count: int, originals: string, outputs: string, change: string, state: string, replaces: bool, added: string},
 *     installing: int,
 *     pills: list<array{taskKey: string, label: string, icon: string, count: int}>,
 *     needsLook: int,
 *     runs: list<array{jobId: int, label: string, icon: string, trigger: string, startedAt: string, count: int}>,
 *     filter: array{task: string, job: int, search: string, runLabel: string},
 *     pagination: array{page: int, pageSize: int, total: int, totalPages: int, rangeStart: int, rangeEnd: int},
 *     sort: array{column: string, direction: string, headers: array<string, array{next: string, arrow: string, aria: string}>},
 *     rows: list<StagedRowView|StagedStandInView>,
 *     installingRows: list<StagedRowView|StagedStandInView>,
 * }
 */
final class StagedFilesPresenter
{
    /** The size of an output whose drive the guard has given up on, which is not asked, so the file may well be there. */
    public const string DRIVE_NOT_ANSWERING = 'Drive not answering';

    /** Within this fraction of the original, an output reads as the same size. */
    private const float SAME_SIZE_TOLERANCE = 0.005;

    /** A row shows the bar and the percentage once its size changed by more than one part in this many, which is 1 percent. */
    private const int SHOWN_CHANGE_DIVISOR = 100;

    public function __construct(
        private readonly TaskRegistry  $taskRegistry,
        private readonly ByteFormatter $bytes,
        private readonly UnreachableRootGuard $rootGuard,
        private readonly TrashPathProvider $trashPaths,
    ) {}

    /**
     * @param array{total: int, page: int, rows: list<StagedOutput|int>, installing: list<StagedOutput|int>} $page The page's rows in order, how many rows the query's filter names, the page they are, and the rows being installed that the page lists apart. A row given by its ID alone is one the page already shows as it is, which the view draws as a stand-in.
     * @param array<int, TaskJob> $jobs The staging runs, by job id.
     * @param array<int, true> $beingAccepted The rows an unfinished Accept run covers.
     * @param array<int, true> $beingInstalled The rows whose own run is putting the output in place now.
     * @param bool $friendlyLabels Whether the setting that names formats as the media table does is on, so a row's report names TrueHD for MediaInfo's "MLP FBA" as the task monitor does.
     * @return StagedPageView
     */
    public function present(WaitingRowsSummary $summary, array $page, array $jobs, array $beingAccepted = [], StagedFilesQuery $query = new StagedFilesQuery(), array $beingInstalled = [], bool $friendlyLabels = false): array
    {
        $pills = [];
        foreach ($summary->tasks as $task) {
            [$label, $icon] = $this->task($task['taskKey']);
            $pills[] = ['taskKey' => $task['taskKey'], 'label' => $label, 'icon' => $icon, 'count' => $task['count']];
        }
        $runs = [];
        foreach ($summary->runs as $run) {
            $job = $jobs[$run['jobId']] ?? null;
            [$label, $icon] = $this->task($run['taskKey']);
            $runs[$run['jobId']] = [
                'jobId'     => $run['jobId'],
                'label'     => $label,
                'icon'      => $icon,
                'trigger'   => $job === null ? '' : TaskMonitorSidePanel::startedLabel($job),
                'startedAt' => $job === null ? $run['stagedAt'] : ($job->startedAt ?? $job->createdAt),
                'count'     => $run['count'],
            ];
        }

        $total = $page['total'];
        $current = $page['page'];
        $offset = ($current - 1) * $query->pageSize;
        $presented = ['rows' => [], 'installing' => []];
        $trashAnswers = [];
        $stats = $this->outputStats(array_values(array_filter([...$page['rows'], ...$page['installing']], static fn(StagedOutput|int $row): bool => $row instanceof StagedOutput)));
        foreach (['rows', 'installing'] as $list) {
            foreach ($page[$list] as $row) {
                if (is_int($row)) {
                    // The page keeps its own row, and the answer says only whether the row is being accepted.
                    $presented[$list][] = ['id' => $row, 'standIn' => true, 'accepting' => isset($beingAccepted[$row]) || isset($beingInstalled[$row])];
                    continue;
                }
                if ($row->report !== null) {
                    $row = self::shownAs($row, ReportFormatNames::shown($row->report, $friendlyLabels));
                }
                [$label] = $this->task($row->taskKey);
                $presented[$list][] = $this->row($row, $label, isset($beingAccepted[$row->id]), $this->goesToTrash($row, $trashAnswers), isset($beingInstalled[$row->id]), $stats);
            }
        }
        $run = $query->job !== 0 ? ($runs[$query->job] ?? null) : null;
        // Originals, Outputs, and Change count only the rows that replace a file, and the files
        // rows add beside their originals have a total of their own, because Accept leaves those
        // originals where they are.
        $originalBytes = $summary->originalBytes;
        $outputBytes = $summary->outputBytes;
        $replaces = $summary->replacingRows > 0;

        return [
            'totals' => [
                'count'     => $summary->count,
                'originals' => $this->bytes->format($originalBytes),
                'outputs'   => $this->bytes->format($outputBytes),
                'change'    => $replaces ? self::signed($this->bytes, $outputBytes - $originalBytes) . ($originalBytes > 0 ? ', ' . self::percent($outputBytes, $originalBytes) : '') : '',
                'state'     => $replaces ? self::sizeState($outputBytes, $originalBytes) : 'same',
                'replaces'  => $replaces,
                'added'     => $summary->addedBytes > 0 ? '+' . $this->bytes->format($summary->addedBytes) : '',
            ],
            // The rows being installed count as waiting nowhere, so the page is told of them apart,
            // and still draws its list when they are all it has.
            'installing' => count($beingInstalled),
            'pills'  => $pills,
            'needsLook' => $summary->needsLook,
            'runs'   => array_values($runs),
            'filter' => [
                'task'     => $query->task,
                'job'      => $query->job,
                'search'   => $query->search,
                'runLabel' => $query->job === 0 ? 'All runs' : ($run === null ? 'Task #' . $query->job : $run['label'] . ' (Task #' . $query->job . ')'),
            ],
            'pagination' => [
                'page'       => $current,
                'pageSize'   => $query->pageSize,
                'total'      => $total,
                'totalPages' => max(1, (int) ceil($total / $query->pageSize)),
                'rangeStart' => $total === 0 ? 0 : $offset + 1,
                'rangeEnd'   => min($offset + $query->pageSize, $total),
            ],
            'sort'   => self::sort($query),
            'rows'   => $presented['rows'],
            'installingRows' => $presented['installing'],
        ];
    }

    /**
     * The applied order, and for each sortable header the direction its click asks for and
     * the arrow it shows. The default order shows no arrow, and aria-sort still names it.
     *
     * @return array{column: string, direction: string, headers: array<string, array{next: string, arrow: string, aria: string}>}
     */
    private static function sort(StagedFilesQuery $query): array
    {
        $direction = $query->descending ? 'desc' : 'asc';
        $headers = [];
        foreach (StagedFilesSort::cases() as $column) {
            $sorted = $column === $query->sort;
            $headers[$column->value] = [
                'next'  => $query->nextDirection($column),
                'arrow' => $sorted && !$query->isDefaultOrder() ? $direction : '',
                'aria'  => $sorted ? ($query->descending ? 'descending' : 'ascending') : 'none',
            ];
        }

        return ['column' => $query->sort->value, 'direction' => $direction, 'headers' => $headers];
    }

    /**
     * A size shown with its sign, as a difference: "−645 MB", "+10 MB", "−1.86 GB".
     * Sizes under a gigabyte are whole units, as the page's meters are.
     */
    public static function signed(ByteFormatter $formatter, int $bytes): string
    {
        $sign = $bytes < 0 ? '−' : '+';
        $size = abs($bytes);

        return $sign . $formatter->formatStaged($size);
    }

    /** The size cell's tooltip on a row that only adds files beside its original. */
    private static function addedTip(int $files): string
    {
        return $files === 1
            ? 'Accept adds this new file beside its original, which stays where it is.'
            : 'Accept adds these new files beside their original, which stays where it is.';
    }

    /** The Accept button's tooltip on a row that only adds files beside its original. */
    private static function acceptBesideTip(int $files): string
    {
        return $files === 1 ? 'Install the new file beside its original' : 'Install the new files beside their original';
    }

    /** The output as a percentage of the original, as "74%". */
    public static function percent(int $output, int $original): string
    {
        return $original > 0 ? (int) round($output / $original * 100) . '%' : '—';
    }

    /** `smaller`, `same` or `larger`, which colors the meter and the difference. */
    public static function sizeState(int $output, int $original): string
    {
        if ($original <= 0 || abs($output - $original) <= $original * self::SAME_SIZE_TOLERANCE) {
            return 'same';
        }

        return $output < $original ? 'smaller' : 'larger';
    }

    /**
     * Whether the output's size differs from the original's by more than 1 percent, decided from
     * the exact sizes, because a percentage rounded to a whole number is off by up to half of one.
     */
    private static function sizeChanged(int $output, int $original): bool
    {
        return $original > 0 && abs($output - $original) * self::SHOWN_CHANGE_DIVISOR > $original;
    }

    /**
     * What the disk says of every output the page shows, by row id and file index, asked in one
     * list of questions. A share is then asked once a read, as {@see UnreachableRootGuard::ask()}
     * groups the questions by root, and the guard's work around a question, such as looking for a
     * share that is away when a file is missing, is done once rather than for each of 500 rows.
     *
     * @param list<StagedOutput> $rows
     * @return array<string, array{type: string, size: int, mtime: int}|false|null>
     */
    private function outputStats(array $rows): array
    {
        $questions = [];
        $keys = [];
        foreach ($rows as $row) {
            foreach ($row->files as $index => $file) {
                if ($file->role->holdsTemp()) {
                    $questions[] = [DiskOps::STAT, $file->tempPath];
                    $keys[] = $row->id . ':' . $index;
                }
            }
        }
        $answers = $questions === [] ? [] : $this->rootGuard->ask($questions);
        $stats = [];
        foreach ($keys as $position => $key) {
            $stats[$key] = UnreachableRootGuard::statAnswer($answers, $position);
        }

        return $stats;
    }

    /**
     * @param array<string, array{type: string, size: int, mtime: int}|false|null> $stats What {@see outputStats()} read.
     * @return StagedRowView
     */
    private function row(StagedOutput $row, string $label, bool $accepting, bool $trashed, bool $installing, array $stats): array
    {
        $outputs = [];
        $partSubtitles = [];
        $parts = 0;
        $probed = false;
        $hasSubtitleText = false;
        foreach ($row->files as $index => $file) {
            if (!$file->role->holdsTemp()) {
                continue;
            }
            $probed = $probed || $file->probe !== null;
            $hasSubtitleText = $hasSubtitleText || $file->role === StagedFileRole::InPlace;
            if ($file->role === StagedFileRole::Part) {
                $parts++;
            }
            $stat = $stats[$row->id . ':' . $index] ?? null;
            if ($file->role === StagedFileRole::PartSidecar) {
                $partSubtitles[] = $this->output($index, $file, $stat);
                continue;
            }
            $outputs[] = $this->output($index, $file, $stat);
        }
        $outputs = self::withPartSubtitles($outputs, $partSubtitles);
        // The cue count of each subtitle output, with the note of cues the run left out, stands in
        // the Outputs table rather than on the row, which says only what is missing.
        foreach ($outputs as $position => $output) {
            $cues = $row->report?->cuesOf($output['name']);
            $outputs[$position]['cues'] = $cues === null ? '' : number_format($cues->cues);
            $outputs[$position]['cuesNote'] = $cues->note ?? '';
        }
        $videoIndex = -1;
        foreach ($row->files as $index => $file) {
            if ($file->role->holdsTemp() && FileTypeService::isPrimaryMediaExtension(FileExtension::of($file->tempPath))) {
                $videoIndex = $index;
                break;
            }
        }
        $adjustments = $accepting || $installing ? [] : $this->adjustments($row);
        // Tesseract read the text of these tasks from images, which Check Spelling shows over it.
        $readsImages = in_array(TaskModel::TesseractEnglish, $this->taskRegistry->get($row->taskKey)?->getModels() ?? [], true);
        // A new subtitle file that Edit Subtitles opens itself, in place of the original, is one
        // output, so its Edit Cues button sits in that file's row rather than in the header,
        // which holds what acts on the whole row.
        $ownFiles = array_filter($row->files, static fn(StagedFile $file): bool => EditorAdjustment::opensWaitingFile($row, $file));
        foreach ($adjustments as $at => $adjustment) {
            if ($ownFiles !== [] && $adjustment['kind'] === StagedAdjustmentKind::OpenEditor->value && $adjustment['editor'] === 'edit-subtitles') {
                unset($adjustments[$at]);
                foreach ($outputs as $position => $output) {
                    $outputs[$position]['editCues'] = isset($ownFiles[$output['index']]) && !$output['missing'];
                    $outputs[$position]['checkSpelling'] = $outputs[$position]['editCues'] && $output['extension'] === 'srt' && $readsImages;
                }
            }
        }

        $subtitleOutputs = [];
        foreach ($accepting || $installing || $videoIndex < 0 ? [] : SubtitleOutputControls::for($row->report->subtitleOutputs ?? [], $row->id, $videoIndex, 0, $row->mediaFileId) as $position => $control) {
            $cues = $row->report?->cuesOf(OutputCues::track($position));
            $subtitleOutputs[] = $control + ['checkSpelling' => $control['editStagedId'] > 0 && $control['format'] === 'srt' && $readsImages, 'cues' => $cues === null ? '' : number_format($cues->cues), 'cuesNote' => $cues->note ?? ''];
        }

        $replaced = $row->replacedBytes();
        // A row that only adds files beside its original has no original to compare with, because
        // Accept leaves the original where it is.
        $adds = $replaced === 0 && !$row->removesOriginal();
        $sourceName = basename(PathNormalizer::toUnix($row->sourcePath));
        $reportDetails = $row->report === null ? [] : $row->report->details;

        return [
            'id'           => $row->id,
            'jobId'        => $row->jobId,
            'taskKey'       => $row->taskKey,
            'taskLabel'    => $label,
            'stagedAt'     => $row->stagedAt,
            'mediaFileId'  => $row->mediaFileId,
            'fileName'     => $sourceName,
            'path'         => PathNormalizer::forDisplay($row->sourcePath),
            'extension'    => strtolower(FileExtension::of($sourceName)),
            'tags'         => $this->tags($row, $parts, $installing),
            'isSplit'      => $parts > 1,
            'originalBytes' => $replaced,
            'outputBytes'  => $row->bytes,
            'size'         => [
                'added'    => $adds,
                'changed'  => self::sizeChanged($row->bytes, $replaced),
                'original' => $this->bytes->format($replaced),
                'output'   => $this->bytes->format($row->bytes),
                'percent'  => self::percent($row->bytes, $replaced),
                'diff'     => self::signed($this->bytes, $row->bytes - $replaced),
                'state'    => $adds ? 'added' : self::sizeState($row->bytes, $replaced),
                'fill'     => $replaced > 0 ? min(100.0, round($row->bytes / $replaced * 100, 1)) : 100.0,
                'tip'      => $adds ? self::addedTip(count($outputs)) : '',
            ],
            'acceptTip'    => $row->removesOriginal() ? 'Install the output over its original' : self::acceptBesideTip(count($outputs)),
            'outputs'      => $outputs,
            'subtitleOutputs' => $subtitleOutputs,
            'hasCues'      => ($row->report->outputCues ?? []) !== [],
            'cuts'         => $parts > 1 ? $this->cuts($outputs) : [],
            'subtitlesTrashedWhole' => $parts > 1 ? self::notNamedIn(StagedChangesPresenter::subtitlesTrashedWhole($row), $installing ? null : $row->reviewReason) : [],
            'hasChanges'   => $probed || $reportDetails !== [] || $hasSubtitleText,
            // The reason of a row recorded before its install says the run stopped, which is not
            // true while the run is still installing. The page shows that the row waits, so the
            // reason Wait When Unsure kept it is given alone.
            'reviewReason' => $installing || $row->reviewReason === null ? null : WaitWhenUnsureSentence::reasonOf($row->reviewReason),
            // A reason the task gives the same for every file is the Needs a look chip's tooltip,
            // because a line under every row that says the same thing is read by nobody.
            'reasonOnChip' => $this->taskRegistry->get($row->taskKey)?->reviewReasonIsTheSameForEveryFile() ?? false,
            'notes'        => self::notes($row),
            'accepting'    => $accepting || $installing,
            'installing'   => $installing,
            'trashed'      => $trashed,
            'originalInTrash' => $this->originalInTrash($row),
            'adjustments'  => array_values($adjustments),
            'rerunnable'   => !$accepting && !$installing && ($this->taskRegistry->get($row->taskKey)?->isTaskPickerEligible() ?? false),
        ];
    }

    /**
     * The buttons of the adjustments the row's task offers on its staged output, such as Adjust
     * Cuts on a split, each with its tooltip and what opens it, in the order the task declares
     * them. A kind that draws what the run found has no button on a row whose report carries
     * nothing for it, as a row staged before the task offered it carries nothing. Open Editor
     * reads the original, so it needs nothing from the report.
     *
     * @return list<array{label: string, tip: string, kind: string, editor: string, item: string}>
     */
    private function adjustments(StagedOutput $row): array
    {
        $definition = $this->taskRegistry->get($row->taskKey);
        if ($definition === null) {
            return [];
        }
        $buttons = [];
        foreach ($definition->stagedAdjustments() as $declared) {
            if ($declared->kind === StagedAdjustmentKind::None) {
                continue;
            }
            if ($declared->kind !== StagedAdjustmentKind::OpenEditor && ($row->report?->adjustmentOf($declared->kind->value) ?? []) === []) {
                continue;
            }
            $buttons[] = $this->button($definition, $declared);
        }

        return $buttons;
    }

    /** @return array{label: string, tip: string, kind: string, editor: string, item: string} */
    private function button(TaskDefinition $definition, StagedAdjustment $declared): array
    {
        return [
            'label' => $declared->text('label'),
            'tip' => match ($declared->kind) {
                StagedAdjustmentKind::Timeline => $declared->flag('removes')
                    ? 'Mark a stretch of the new file to cut out, and run ' . $definition->getLabel() . ' again'
                    : 'Move, add, or remove the ' . $declared->text('marks') . ' on the timeline of the original, and run ' . $definition->getLabel() . ' again',
                StagedAdjustmentKind::ChooseItems => 'Choose the ' . $declared->text('items') . ' to keep' . ($declared->flag('orders') ? ' and their order' : '') . ', and run ' . $definition->getLabel() . ' again',
                default => $declared->text('editor') === 'track-editor'
                    ? NameMark::fromStars('Open the original in *Edit Tracks* with the presets and edits of this run, and run *Edit Tracks* again from there')
                    : NameMark::fromStars('Open the original in *Edit Subtitles* with the options of this run, and run ') . $definition->getLabel() . ' again from there',
            },
            'kind' => $declared->kind->value,
            'editor' => $declared->text('editor'),
            'item' => $declared->text('item'),
        ];
    }


    /**
     * The report's sentences, which the task monitor shows below the file, such as why a split's
     * cut is where it is. The reason a look is asked for is left out, because the row's own warning
     * line gives it, and so is a sentence that states the sizes before and after, because the row
     * shows them.
     *
     * @return list<string>
     */
    private static function notes(StagedOutput $row): array
    {
        $notes = [];
        foreach ($row->report === null ? [] : $row->report->details as $detail) {
            if ($detail->kind === FileReportDetail::TEXT && $detail->text !== '' && !$detail->sizes && $detail->text !== $row->reviewReason) {
                $text = self::withoutTheFarCutsLine($detail->text, $row->reviewReason);
                if ($text !== '') {
                    $notes[] = $text;
                }
            }
        }

        return $notes;
    }

    /**
     * The note without its cut line when the row's reason already says how far that one cut lies
     * from where it was expected, such as "Cut at 4:50, at a black screen 0:39 before the expected
     * 5:29." under the reason "The cut at 4:50 lies 0:39 before the expected 5:29.". A line that
     * names several cuts stays, because it also says where the other cuts are.
     */
    private static function withoutTheFarCutsLine(string $note, ?string $reviewReason): string
    {
        if ($reviewReason === null || !str_starts_with($note, 'Cut at ')) {
            return $note;
        }
        $end = strpos($note, '. ');
        $line = $end === false ? $note : substr($note, 0, $end + 1);
        if (preg_match('/^Cut at [0-9:.]+, at [^;]* ([0-9:.]+ (?:before|after) the expected [0-9:.]+)\.$/', $line, $far) !== 1
            || str_contains($line, ' and at ')
            || !str_contains($reviewReason, ' lies ' . $far[1])) {
            return $note;
        }

        return $end === false ? '' : ltrim(substr($note, $end + 1));
    }

    /**
     * The row with its report as the page names formats, and with its review reason worded as the
     * report's own sentence for it, so both name a track alike and {@see notes()} finds the sentence.
     */
    private static function shownAs(StagedOutput $row, FileReport $shown): StagedOutput
    {
        foreach ($row->report->details ?? [] as $at => $detail) {
            if ($detail->text !== '' && $detail->text === $row->reviewReason) {
                $row = $row->withReviewReason($shown->details[$at]->text);
            }
        }

        return $row->withReport($shown);
    }

    /**
     * The index of the entry Play reads the original from when a split's stopped install already
     * sent it to the trash, or null when the original plays from its library path. The disk is
     * asked through the guard, so a silent share answers null at once and the page still draws.
     */
    private function originalInTrash(StagedOutput $row): ?int
    {
        $index = SplitOriginalInTrash::archiveIndexOf($row);
        if ($index === null) {
            return null;
        }

        return $this->rootGuard->fileExists($row->sourcePath) === false && $this->rootGuard->fileExists($row->files[$index]->finalPath) === true ? $index : null;
    }

    /**
     * Whether Reject moves every output of this row to the trash rather than deleting it, as
     * {@see \App\Tasks\Staging\StagedOutputDecisions} decides per file. The trash folder is
     * asked through the guard first, so a silent share answers at once, and a root the guard
     * has marked counts as deleting. `$answers` holds one answer per trash folder for this
     * render, so a page whose rows share a library asks once.
     *
     * @param array<string, bool> $answers
     */
    private function goesToTrash(StagedOutput $row, array &$answers): bool
    {
        foreach ($row->files as $file) {
            if (!$file->role->holdsTemp()) {
                continue;
            }
            if ($this->rootGuard->isMarked($file->finalPath)) {
                return false;
            }
            $folder = $this->trashPaths->decidingFolder($file->finalPath);
            $answers[$folder] ??= $this->rootGuard->directoryExists($folder) === true
                && $this->trashPaths->unavailableReason($file->finalPath) === '';
            if (!$answers[$folder]) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array{type: string, size: int, mtime: int}|false|null $stat What the disk said of the file's temp path.
     * @return StagedOutputView
     */
    private function output(int $index, StagedFile $file, array|false|null $stat): array
    {
        $name = basename(PathNormalizer::toUnix($file->finalPath));
        // Asked from a child on a share, so a silent share shows no size rather than holding the page.
        // No answer is not a missing file, so the row says the drive does not answer.
        $size = is_array($stat) ? $stat['size'] : false;
        $answered = $stat !== null;
        // A run that stopped while it installed a split leaves some parts at their final names,
        // which Accept passes over, so the row says where they are rather than that they are gone.
        $placed = $size === false && $answered && StagedOutputInstaller::isPlaced($file) && is_array($this->rootGuard->stat($file->finalPath));
        $length = $file->lengthSeconds ?? $file->probe?->durationSeconds;

        $final = PathNormalizer::forDisplay($file->finalPath);
        // While the file waits where its run wrote it, the copy button copies that path, which
        // is where the file is, and names the path Accept installs it at, where nothing is yet.
        $waits = $size !== false;

        return [
            'index'        => $index,
            'name'         => $name,
            'path'         => $final,
            'copyPath'     => $waits ? PathNormalizer::forDisplay($file->tempPath) : $final,
            'copyTip'      => $waits ? 'Copy the full path where the file waits now. Accept installs it at ' . $final . '.' : 'Copy the full path',
            'copyLabel'    => $waits ? 'Copy the full path where ' . $name . ' waits now' : 'Copy the full path of ' . $name,
            'extension'    => strtolower(FileExtension::of($name)),
            'isPart'       => $file->role === StagedFileRole::Part,
            'startSeconds' => $file->startSeconds,
            'lengthSeconds' => $length,
            'start'        => $file->startSeconds !== null ? DurationFormatter::cutTenths($file->startSeconds) : '',
            'length'       => $length !== null ? DurationFormatter::position($length) : '',
            'size'         => match (true) {
                $size !== false => $this->bytes->format($size),
                !$answered => self::DRIVE_NOT_ANSWERING,
                $placed => 'In the folder',
                default => 'Missing',
            },
            'missing'      => $size === false && $answered && !$placed,
            'answered'     => $answered,
            'placed'       => $placed,
            'editCues'     => false,
            'checkSpelling' => false,
            'cues'         => '',
            'cuesNote'     => '',
            'subtitles'    => [],
        ];
    }

    /**
     * The outputs with each part's own subtitles moved under the part they were cut for. A
     * subtitle beside a part is named after the part, as "Show S01E01.en.srt" is after
     * "Show S01E01.mkv", and shows its file name. A subtitle in a Subs folder is in the part's own
     * folder there, as "Subs/Show S01E01/2_English.srt" is, and shows that path from the part's
     * folder, because its file name alone is the same for every part. When two parts' names both
     * fit, as "Show S01E1" and "Show S01E1.5" would, the longer name wins. A subtitle no part
     * claims stays a row of its own after the parts.
     *
     * @param list<StagedOutputView> $outputs
     * @param list<StagedOutputView> $subtitles
     * @return list<StagedOutputView>
     */
    private static function withPartSubtitles(array $outputs, array $subtitles): array
    {
        $claimed = [];
        $unclaimed = [];
        foreach ($subtitles as $subtitle) {
            $path = PathNormalizer::toUnix($subtitle['path']);
            $owner = null;
            $ownerStem = '';
            $label = '';
            foreach ($outputs as $at => $output) {
                if (!$output['isPart']) {
                    continue;
                }
                $part = PathNormalizer::toUnix($output['path']);
                $folder = dirname($part);
                $stem = SidecarFiles::stem(basename($part));
                if (strlen($stem) <= strlen($ownerStem)) {
                    continue;
                }
                if (dirname($path) === $folder && str_starts_with(basename($path), $stem . '.')) {
                    [$owner, $ownerStem, $label] = [$at, $stem, basename($path)];
                } elseif (basename(dirname($path)) === $stem && dirname($path, 3) === $folder) {
                    [$owner, $ownerStem, $label] = [$at, $stem, substr($path, strlen($folder) + 1)];
                }
            }
            if ($owner === null) {
                $unclaimed[] = $subtitle;
                continue;
            }
            $claimed[$owner][] = [
                // The path from the part's folder takes the separator the full path shows.
                'name'    => str_contains($subtitle['path'], '\\') ? str_replace('/', '\\', $label) : $label,
                'path'    => $subtitle['path'],
                'copyPath' => $subtitle['copyPath'],
                'copyTip' => $subtitle['copyTip'],
                'copyLabel' => $subtitle['copyLabel'],
                'size'    => $subtitle['size'],
                'missing' => $subtitle['missing'],
            ];
        }
        $listed = [];
        foreach ($outputs as $at => $output) {
            $output['subtitles'] = $claimed[$at] ?? [];
            $listed[] = $output;
        }

        return [...$listed, ...$unclaimed];
    }

    /**
     * The subtitle files that go to the trash whole, without those the Needs a look line of the row
     * already names, so the row says it once. The line names them as the split wrote
     * it, "The subtitle file A cannot be cut", or "The subtitle files A, B, and C cannot be cut",
     * so a file counts as named only where a whole entry of that list is its file name, and a file
     * whose file name merely ends like a named one keeps its sentence.
     *
     * @param list<string> $names
     * @return list<string>
     */
    private static function notNamedIn(array $names, ?string $reason): array
    {
        if ($reason === null || $reason === '') {
            return $names;
        }

        return array_values(array_filter($names, static fn(string $name): bool => preg_match(
            '~(?:\bfiles? |, | and )' . preg_quote($name, '~') . '(?=,| and | cannot be cut)~u',
            $reason,
        ) !== 1));
    }

    /**
     * The cut points between parts, each as a share of the whole for the timeline, and named where
     * its part starts when the segment list says so, because the list can end a part a frame before
     * the next one starts, so the strip, the part's Starts column, and the row's note name one time.
     *
     * @param list<StagedOutputView> $outputs
     * @return list<array{at: string, share: float, width: float, label: string}>
     */
    private function cuts(array $outputs): array
    {
        // A part's own subtitle is beside the part and is no stretch of the timeline.
        $outputs = array_values(array_filter($outputs, static fn(array $output): bool => $output['isPart']));
        $total = 0.0;
        foreach ($outputs as $output) {
            $total += $output['lengthSeconds'] ?? 0.0;
        }
        if ($total <= 0.0) {
            return [];
        }

        $segments = [];
        $position = 0.0;
        foreach ($outputs as $output) {
            $length = $output['lengthSeconds'] ?? 0.0;
            $episode = preg_match('/S\d+E\d+/i', $output['name'], $match) === 1 ? ' (' . strtoupper($match[0]) . ')' : '';
            $segments[] = [
                'at'    => DurationFormatter::cutTenths($output['startSeconds'] ?? $position),
                'share' => round($position / $total * 100, 2),
                'width' => round($length / $total * 100, 2),
                'label' => 'Part ' . (count($segments) + 1) . $episode,
            ];
            $position += $length;
        }

        return $segments;
    }

    /**
     * The chips under the file name: the number of parts for a split, else the report's own
     * tag details, else its summary, then Installing while the row's own run puts the output in
     * place, or Needs a look when the task was unsure.
     *
     * @return list<array{text: string, kind: string}>
     */
    private function tags(StagedOutput $row, int $parts, bool $installing): array
    {
        $tags = $this->outputTags($row, $parts);
        if ($installing) {
            $tags[] = ['text' => 'Installing', 'kind' => 'installing'];
        } elseif ($row->reviewReason !== null) {
            $tags[] = ['text' => 'Needs a look', 'kind' => 'warn'];
        }

        return $tags;
    }

    /** @return list<array{text: string, kind: string}> */
    private function outputTags(StagedOutput $row, int $parts): array
    {
        if ($parts > 1) {
            return [['text' => $parts . ' parts', 'kind' => 'split']];
        }

        $tags = [];
        foreach ($row->report === null ? [] : $row->report->details as $detail) {
            if ($detail->kind === FileReportDetail::TAGS && $detail->label === AssSrtReport::TRANSLATED_LABEL) {
                // A detail whose label is no noun names what its count counts, as the ASS tags a
                // Remove ASS Tags from SRT Files run translated, whose items each count one kind.
                $translated = AssSrtReport::tagCount($detail->items);
                $tags[] = ['text' => CountFormatter::format($translated) . ' ' . CountFormatter::noun($translated, 'ASS tag translated to SRT formatting', 'ASS tags translated to SRT formatting'), 'kind' => ''];
            } elseif ($detail->kind === FileReportDetail::TAGS && $detail->label !== '') {
                $count = count($detail->items);
                $label = strtolower($detail->label);
                if ($count === 1) {
                    $label = match ($label) {
                        'tracks' => 'track',
                        'languages' => 'language',
                        'parts' => 'part',
                        'outputs' => 'output',
                        'rules' => 'rule',
                        'subtitles' => 'subtitle',
                        default => $label,
                    };
                }
                $tags[] = ['text' => $count . ' ' . $label, 'kind' => ''];
            }
        }
        if ($tags === [] && $row->report !== null && $row->report->summary !== '') {
            $tags[] = ['text' => $row->report->summary, 'kind' => ''];
        }

        return $tags;
    }

    /** @return array{string, string} The task's label and icon. */
    private function task(string $taskKey): array
    {
        $definition = $this->taskRegistry->get($taskKey);

        return $definition === null ? [$taskKey, Icon::TaskFallback->glyph()] : [$definition->getLabel(), $definition->getIcon()];
    }

}
