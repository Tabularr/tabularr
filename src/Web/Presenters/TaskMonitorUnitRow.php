<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\RowCast;
use App\Tasks\Batch\Models\ReportUnitGroup;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileUseCheckReport;
use App\Tasks\Execution\History\OutcomeTally;
use App\Tasks\Execution\History\ReportUnitState;
use App\Tasks\Execution\History\TaskMonitorTab;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultWording;
use App\Tasks\User\Rename\RenameReport;

/**
 * One season's or title's row of the task monitor, worked out from its unit row: its name, its
 * status, the task's report for it, and the mix of its files in the task's own words, as "19
 * renamed, 1 failed".
 *
 * task-monitor-unit.php draws it, so the view holds no rule of its own.
 */
final readonly class TaskMonitorUnitRow
{
    /**
     * @param list<FileReportDetail> $details
     * @param string $checkTooltip The tooltip of the result line of a title a check of Skip Files in
     *        Use deferred, which names that check and where it is set, or ''.
     * @param string $nameTail The part of the name after the title, where the unit is and its season,
     *        which the row keeps whole while it shortens the title, or '' for a name of one part.
     */
    public function __construct(
        public int                  $id,
        public string               $name,
        public string               $newName,
        public TaskMonitorRowStatus $status,
        public string               $result,
        public string               $mix,
        public int                  $fileCount,
        public array                $details,
        public bool                 $open,
        public string               $checkTooltip = '',
        public string               $nameTail = '',
    ) {}

    /**
     * @param array<string, mixed> $row a row of {@see \App\Tasks\Execution\History\JobReportUnitRepository::unitPage()}
     */
    public static function fromRow(array $row, TaskResultProfile $profile, TaskResultWording $wording, string $category, bool $dryRun): self
    {
        $state = ReportUnitState::tryFrom(RowCast::int($row['state'] ?? 0)) ?? ReportUnitState::Queued;
        $files = OutcomeTally::fromStored($row['counts_json'] ?? null);
        $report = FileReport::fromJson(RowCast::nullableString($row['report_json'] ?? null), $problem);
        $status = TaskMonitorRowStatus::ofUnit($state, $profile, $category, $dryRun);

        // A title whose folder the run renames, or would rename, is named with the folder's new
        // name beside its old one, as the rename's own row was.
        $details = $report !== null ? $report->details : [];
        $rename = array_find($details, static fn(FileReportDetail $detail): bool => $detail->kind === FileReportDetail::TAGS && $detail->label === RenameReport::NEW_NAME && count($detail->items) === 1);
        $details = array_values(array_filter($details, static fn(FileReportDetail $detail): bool => $detail !== $rename));

        $mix = self::mix($files, $profile, $wording, $dryRun);
        $result = match (true) {
            $state === ReportUnitState::Queued     => 'Queued',
            $state === ReportUnitState::Processing => 'Processing',
            $report !== null && $report->summary !== '' => $report->summary,
            default                                => '',
        };

        [, $tail] = ReportUnitGroup::nameParts(Cast::toString($row['group_key'] ?? ''), Cast::toString($row['group_label'] ?? ''));

        return new self(
            RowCast::int($row['id'] ?? 0),
            Cast::toString($row['group_label'] ?? ''),
            $rename?->items[0]['text'] ?? '',
            $status,
            $result,
            $mix,
            $files->total(),
            $details,
            (bool) ($row['open'] ?? false),
            FileUseCheckReport::tooltip($report),
            $rename === null ? $tail : '',
        );
    }

    /** The part of the name before {@see $nameTail}, the title the row shortens when it is too narrow. */
    public function nameHead(): string
    {
        return $this->nameTail === '' ? $this->name : substr($this->name, 0, -strlen($this->nameTail));
    }

    /** The row's result line: the task's report for the unit, or what its files came to when the task gave none. */
    public function resultLine(): string
    {
        return $this->result !== '' ? $this->result : $this->filesLine();
    }

    /** Whether the row counts its files under the result line, which a unit still in the run and one the result line already counts do not. */
    public function showsFilesLine(): bool
    {
        return $this->result !== '' && !$this->status->isPending();
    }

    /** What the row's files came to, as "20 files: 19 renamed, 1 failed", which counts every file the unit holds. */
    public function filesLine(): string
    {
        $count = CountFormatter::withNoun($this->fileCount, 'file', 'files');

        return $this->mix === '' ? $count : $count . ': ' . $this->mix;
    }

    /** The files' mix in the task's words for each tab, the worst first. */
    private static function mix(OutcomeTally $files, TaskResultProfile $profile, TaskResultWording $wording, bool $dryRun): string
    {
        return $files->mix(static function (TaskMonitorTab $tab) use ($profile, $wording, $dryRun): ?string {
            if ($tab === TaskMonitorTab::Blocked) {
                return $wording->blockedWords();
            }
            $label = $tab->label($profile, $wording, $dryRun);

            return $label === null ? null : self::inSentence($label);
        });
    }

    /** A tab's label as it reads in a sentence, as "would change" for "Would Change", with an acronym kept. */
    private static function inSentence(string $label): string
    {
        $words = preg_split('/(\s+)/', $label, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$label];

        return implode('', array_map(static fn(string $word): string => preg_match('/^\p{Lu}{2,}/u', $word) === 1 ? $word : mb_strtolower($word), $words));
    }
}
