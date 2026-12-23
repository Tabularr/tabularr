<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Platform\HostPlatform;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Tasks\Batch\Results\BlockedReasons;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Jobs\TaskJob;
use App\Web\Config\Icon;

/**
 * What a run did to one file, in plain words, for the card a click on the file's status chip opens
 * in the media table.
 *
 * It reads the run's own result for the file, the row the task monitor shows, and says it the way
 * a person who never opened the monitor reads it: which task, when the run ended, what the task
 * did to the file, and why when the run says why. A rename names the old name and the new one.
 * Command output stays in the task log, which the card's Open the Task Log button opens for
 * troubleshooting.
 */
final readonly class TaskFileCard
{
    /**
     * @param string $taskName the task's name
     * @param string $taskIcon the task's icon, as classes
     * @param string $laneState the state the file's chip draws, which colors the card's chip
     * @param string|null $endedAt when the run ended, or null while it has not
     * @param string $runState "running", "waiting", or "ended"
     * @param string $said what the task did to the file, as one sentence
     * @param string $reason the run's own sentence about the file, or ""
     * @param string $oldName the file's name before a rename, or ""
     * @param string $newName the file's name after a rename, or ""
     * @param list<FileReportDetail> $details the report's tags and sentences, without its command output
     */
    public function __construct(
        public string $taskName,
        public string $taskIcon,
        public string $laneState,
        public ?string $endedAt,
        public string $runState,
        public string $said,
        public string $reason,
        public string $oldName,
        public string $newName,
        public array $details,
    ) {}

    /**
     * The card of a run's result for one file.
     *
     * @param array<mixed> $row the run's row for the file, as the task monitor reads it, or [] when the run has none
     * @param string $laneState the state the file's chip draws, or "" for one this card does not know
     */
    public static function of(TaskJob $job, ?TaskDefinition $definition, array $row, string $laneState, ?HostPlatform $platform = null): self
    {
        $lifecycle = JobLifecycle::tryFrom($job->status);
        $runState = match (true) {
            $lifecycle === JobLifecycle::Queued => 'waiting',
            $lifecycle?->isActive() === true    => 'running',
            default                             => 'ended',
        };
        $glyph = $definition?->getIcon() ?? '';

        $problem = null;
        $report = FileReport::fromJson(isset($row['report_json']) ? Cast::toString($row['report_json']) : null, $problem);
        [$oldName, $newName] = self::renamed($row, $platform);

        return new self(
            taskName: $definition?->getLabel() ?? 'A task',
            taskIcon: $glyph === '' ? Icon::TaskFallback->classes() : 'fa-solid ' . $glyph,
            laneState: RowLaneState::tryFrom($laneState)->value ?? '',
            endedAt: $runState === 'ended' ? ($job->finishedAt ?? $job->updatedAt) : null,
            runState: $runState,
            said: $row === [] ? 'This run has no result for this file.' : self::said($definition, $row, $report),
            reason: self::sentence($report->summary ?? ''),
            oldName: $oldName,
            newName: $newName,
            details: array_values(array_filter(
                $report !== null ? $report->details : [],
                static fn(FileReportDetail $detail): bool => $detail->kind !== FileReportDetail::OUTPUT,
            )),
        );
    }

    /**
     * What the task did to the file, as the task monitor's row status reads the run's result.
     *
     * @param array<mixed> $row
     */
    private static function said(?TaskDefinition $definition, array $row, ?FileReport $report): string
    {
        $status = strtolower(trim(Cast::toString($row['status'] ?? 'queued')));
        $effect = Cast::toString($row['effect'] ?? '');
        $newFileId = Cast::toInt($row['new_media_file_id'] ?? 0);
        $changed = $effect === 'changed'
            || Cast::toInt($row['matched'] ?? 0) === 1
            || ($effect === '' && ($newFileId > 0 || in_array($status, ['changed', 'found', 'matched'], true)));
        $rowStatus = TaskMonitorRowStatus::of(
            $status,
            $effect,
            $changed,
            $definition?->getResultProfile() ?? TaskResultProfile::Mutation,
            $definition?->getCategory() ?? '',
            $report,
            $report !== null && $definition !== null && BlockedReasons::contain($definition->getClassName(), $report->summary),
            Cast::toInt($row['restored'] ?? 0) === 1,
        );
        $changedWord = $definition?->getResultWording()->changed ?? 'changed';

        return match ($rowStatus) {
            TaskMonitorRowStatus::Queued          => 'This file waits for its turn in the run.',
            TaskMonitorRowStatus::Processing      => 'The task is working on this file now.',
            TaskMonitorRowStatus::Changed         => 'The task ' . $changedWord . ' this file.',
            TaskMonitorRowStatus::WouldChange     => 'The task would change this file. This run was a dry run, so nothing changed.',
            TaskMonitorRowStatus::Found           => 'The task found what it looks for in this file.',
            TaskMonitorRowStatus::Passed          => 'The task checked this file and found nothing wrong.',
            TaskMonitorRowStatus::Flagged         => 'The task found a problem in this file.',
            TaskMonitorRowStatus::Staged          => NameMark::fromStars('The task made a new version of this file, which waits in *Staged Files* to be accepted or rejected.'),
            TaskMonitorRowStatus::WaitingInStaged => NameMark::fromStars('The task left this file as it was, because the output of an earlier run still waits in *Staged Files*.'),
            TaskMonitorRowStatus::Unchanged       => 'The task left this file unchanged.',
            TaskMonitorRowStatus::Skipped         => 'The task skipped this file.',
            TaskMonitorRowStatus::Deferred        => 'The task put this file off, because another program was using it. A later run can take it.',
            TaskMonitorRowStatus::Blocked         => 'The task could not change this file.',
            TaskMonitorRowStatus::Rejected        => NameMark::fromStars('The new version the task made was rejected in *Staged Files*, so the file stays as it was.'),
            TaskMonitorRowStatus::Restored        => 'The task ' . $changedWord . ' this file, and the original was put back later.',
            TaskMonitorRowStatus::Failed          => 'The task failed on this file.',
        };
    }

    /**
     * The file's name before and after a rename, or two empty names when the run gave the file no
     * new name.
     *
     * @param array<mixed> $row
     * @return array{string, string}
     */
    private static function renamed(array $row, ?HostPlatform $platform): array
    {
        $old = PathNormalizer::baseName(Cast::toString($row['file_path'] ?? ''), $platform);
        $new = PathNormalizer::baseName(Cast::toString($row['new_file_path'] ?? ''), $platform);

        return $old !== '' && $new !== '' && $old !== $new ? [$old, $new] : ['', ''];
    }

    /** A report's summary as a sentence, which ends with a period unless it ends with other punctuation. */
    private static function sentence(string $summary): string
    {
        $text = trim($summary);
        if ($text === '') {
            return '';
        }

        return preg_match('/[.!?…:]$/u', $text) === 1 ? $text : $text . '.';
    }
}
