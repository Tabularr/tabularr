<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\ImageCache\ArtworkCacheStore;
use App\ImageCache\IconCacheStore;
use App\Library\Cleanup\TrashVolumeRecorder;
use App\MediaTable\OnlinePresets\OnlinePresets;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\StepStages;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Housekeeping\DirectorySizeMeter;
use App\Tasks\Housekeeping\HlsSessionSweeper;
use App\Tasks\Housekeeping\RetiredArtifactRemover;
use App\Tasks\Housekeeping\RuntimeLogCapper;
use App\Tasks\Housekeeping\SessionFileSweeper;
use App\Tasks\Housekeeping\TempDirectorySweeper;
use App\Tasks\Housekeeping\TrashRetentionSweeper;
use App\Tasks\Housekeeping\TrashRootWait;
use Override;

/**
 * The recurring housekeeping that touches the filesystem, as opposed to
 * {@see PruneHistoryAndLogsSystemTask}, which prunes databases and log archives.
 *
 * It is a separate task rather than more steps on maintenance for two reasons, and the
 * second is the one that decides it.
 *
 * The first is cadence. Database pruning is a daily-at-worst concern. Someone who streams
 * a lot may want stale HLS sessions and worker scratch directories collected several times
 * a day, and the existing Settings, Schedules UI gives them that for free the moment this
 * has its own schedule row, with no new setting and no new code.
 *
 * The second is blast radius. Every step here deletes files. {@see PruneHistoryAndLogsSystemTask}
 * deletes rows and rotated archives, which are recoverable from a backup, and a deleted
 * media file is not. Keeping them apart means a user who is nervous about the filesystem
 * half can disable this schedule without also giving up job-history pruning, and it keeps
 * the review bar for "one more step" honest in both places.
 *
 * The steps run in order, cheapest first, and each is independently gated.
 * {@see RuntimeLogCapper} truncates raw stdout logs and expires per-job ones.
 * {@see RetiredArtifactRemover} deletes artifacts of components the app no longer runs.
 * {@see SessionFileSweeper} expires abandoned PHP session files.
 * {@see ArtworkCacheStore} unlinks artwork cache entries past their TTL.
 * {@see IconCacheStore} unlinks proxied icon and search entries past theirs.
 * {@see OnlinePresets} deletes a list that is older than a day, or that Online Presets may not read.
 * {@see TempDirectorySweeper} removes scratch directories whose process is gone.
 * {@see HlsSessionSweeper} removes HLS sessions with no live transcode.
 * {@see TrashRetentionSweeper} expires trashed files, and is off unless configured.
 * {@see DirectorySizeMeter} measures the data directories for Settings, Status.
 *
 * The meter runs last on purpose. It reports what is left after the sweeps, so the sizes a
 * user sees are the steady-state ones rather than a high-water mark.
 *
 * A failing step does not abort the rest. Every step runs, and the task ends failed only
 * when at least one of them did. Nothing here touches media identity, covered in
 * docs/MEDIA_IDENTITY.md, and nothing deletes by walking the trash directory. The size step
 * walks it only to measure. See {@see TrashRetentionSweeper} for why that distinction
 * matters.
 */
class FileCleanupSystemTask implements ExecutableTask
{
    public function __construct(
        private readonly RuntimeLogCapper       $runtimeLogCapper,
        private readonly RetiredArtifactRemover $retiredArtifactRemover,
        private readonly SessionFileSweeper     $sessionFileSweeper,
        private readonly ArtworkCacheStore      $artworkCacheStore,
        private readonly IconCacheStore         $iconCacheStore,
        private readonly OnlinePresets          $onlinePresets,
        private readonly TempDirectorySweeper   $tempDirectorySweeper,
        private readonly HlsSessionSweeper      $hlsSessionSweeper,
        private readonly TrashRetentionSweeper  $trashRetentionSweeper,
        private readonly DirectorySizeMeter     $directorySizeMeter,
        private readonly LoggerInterface        $logger,
        private readonly ResultHandler          $resultHandler,
        private readonly TaskDeadline $deadline,
        private readonly TrashRootWait $trashRootWait,
        private readonly TrashVolumeRecorder $trashVolumeRecorder,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        return Result::success('Input validated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<TaskOutcome|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $this->logger->debug('execute: jobId=' . $context->getJobId(), LogCategory::forClass(self::class));

        // Each entry pairs a label with a deferred call, so the work happens inside the
        // loop, where progress is reported, rather than while the array is built.
        // `did` names what the step cleaned up, for the closing sentence, when its count
        // is non-zero. Its absence marks a step whose count is not a removal. The directory
        // meter returns how many directories it measured, which is never zero on a working
        // install and would make every idle sweep look like it cleaned something up.
        // `trash` marks the first step that opens the trash, which waits for the folders it
        // lives in through TrashRootWait, because this task names no target the background
        // runner could ask about.
        /** @var list<array{label: string, did?: string, trash?: true, run: callable(): Result<int>}> $steps */
        $steps = [
            ['label' => 'Runtime logs', 'did' => 'oversized runtime logs', 'run' => fn(): Result => $this->runtimeLogCapper->run()],
            ['label' => 'Retired artifacts', 'did' => 'retired files', 'run' => fn(): Result => $this->retiredArtifactRemover->run()],
            ['label' => 'Session files', 'did' => 'expired session files', 'run' => fn(): Result => $this->sessionFileSweeper->run()],
            ['label' => 'Artwork cache', 'did' => 'cached artwork', 'run' => fn(): Result => $this->sweepArtworkCache()],
            ['label' => 'Icon cache', 'did' => 'cached icons', 'run' => fn(): Result => $this->sweepIconCache()],
            ['label' => 'Online presets', 'did' => 'kept lists of online presets', 'run' => fn(): Result => $this->sweepOnlinePresets()],
            ['label' => 'Temp folders', 'did' => 'temporary files', 'run' => fn(): Result => $this->tempDirectorySweeper->run()],
            ['label' => 'HLS sessions', 'did' => 'finished streaming sessions', 'run' => fn(): Result => $this->hlsSessionSweeper->run()],
            ['label' => 'Trash retention', 'did' => 'expired items in the trash', 'trash' => true, 'run' => fn(): Result => $this->trashRetentionSweeper->run()],
            ['label' => 'Trash volumes', 'run' => fn(): Result => $this->trashVolumeRecorder->run()],
            ['label' => 'Folder sizes', 'run' => fn(): Result => $this->directorySizeMeter->run()],
        ];

        $stages = StepStages::declare(array_column($steps, 'label'), $reporter);
        $reporter->emit('running', 5, 'Starting file cleanup.', null, 'info');

        $total = count($steps);
        $completed = 0;
        $failures = [];
        /** @var list<string> $did phrases from the steps that actually removed something */
        $did = [];

        foreach ($steps as $step) {
            $stopped = $this->deadline->runLimitFailure();
            if ($stopped !== null) {
                return $stopped;
            }

            $this->logger->verbose('Running cleanup step: ' . $step['label'], LogCategory::forClass(self::class));
            if (isset($step['trash'])) {
                $before = min(95, (int) (($completed / $total) * 95));
                $this->trashRootWait->await(static function (string $line) use ($reporter, $before): void {
                    $reporter->emit('running', $before, $line, null, 'info');
                });
            }

            $result = ($step['run'])();
            $this->resultHandler->log($result, __METHOD__);

            $completed++;
            $percent = min(95, (int) (($completed / $total) * 95));
            // The step's line is written at once, because the next step calls nothing until it ends.
            $reporter->writeNextLine();

            if ($result->isFailure()) {
                $failures[] = $step['label'];
                $stages->failed(rtrim(self::summarize($result), '.') . '.');
                $reporter->emit('running', $percent, $step['label'] . ' failed: ' . self::summarize($result), null, 'error');
                continue;
            }

            if (isset($step['did']) && $result->getValue() > 0) {
                $did[] = $step['did'];
            }
            isset($step['did']) && $result->getValue() === 0
                ? $stages->leftOut('')
                : $stages->done(isset($step['did']) ? CountFormatter::format($result->getValue()) . ' cleaned up' : '');
            $reporter->emit('running', $percent, $step['label'] . ': ' . self::summarize($result), null, 'info');
        }

        if ($failures !== []) {
            $message = 'File cleanup completed with failures: ' . implode(', ', $failures) . '.';
            $reporter->emit('failed', 100, $message, null, 'error');
            return Result::runtimeFailure($message)->withCategory(LogCategory::forClass(self::class));
        }

        // Name what was cleaned up rather than that the steps ran. This sentence is the
        // task monitor's closing line, the dashboard's "Last:" line and the event history's
        // row. A sweep that removed nothing is the idle tick and is not notable, which is
        // what keeps it out of that history.
        $message = $did === []
            ? NameMark::fromStars('*Clean Up Tabularr Data* found nothing to clean up.')
            : NameMark::fromStars('*Clean Up Tabularr Data* cleaned up ') . ListWords::joined($did) . '.';

        return Result::successWithObject(new SystemTaskOutcome($message, $did !== []), $message, $did !== [] ? LogLevel::Info : LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The artwork cache sweeps itself. The store owns its own directory layout and TTLs, so
     * asking it is what keeps this task from growing a second opinion about either.
     *
     * @return Result<int>
     */
    private function sweepArtworkCache(): Result
    {
        $deleted = $this->artworkCacheStore->sweepExpired();

        return Result::successWithInt(
            $deleted,
            'Deleted ' . CountFormatter::withNoun($deleted, 'expired artwork cache file', 'expired artwork cache files') . '.',
            $deleted > 0 ? LogLevel::Info : LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The icon cache sweeps itself, and the TTLs come from the registry rather than the
     * store, because the controller reads them from there too and a second opinion here
     * would let the sweep delete an entry a read still serves.
     *
     * The hit TTL passed is the icon one, which is the longer of the two the controller
     * uses. A search entry is a `.cache` file under the shorter search TTL, so it stops
     * being served well before it is swept. That is the safe direction: a sweep that
     * deletes what a read would still serve is a bug, and one that lingers is a delay.
     *
     * @return Result<int>
     */
    private function sweepIconCache(): Result
    {
        $deleted = $this->iconCacheStore->sweepExpired(
            SettingsRegistry::ICON_PROXY_CACHE_TTL_SECONDS,
            SettingsRegistry::ICON_PROXY_MISS_CACHE_TTL_SECONDS,
        );

        return Result::successWithInt(
            $deleted,
            'Deleted ' . CountFormatter::withNoun($deleted, 'expired icon cache file', 'expired icon cache files') . '.',
            $deleted > 0 ? LogLevel::Info : LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<int> */
    private function sweepOnlinePresets(): Result
    {
        $deleted = $this->onlinePresets->sweep(time());

        return Result::successWithInt($deleted, $deleted > 0 ? 'Deleted the kept list of online presets.' : 'No list of online presets to delete.', $deleted > 0 ? LogLevel::Info : LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * A step's own message, minus its bracketed class-name prefix. The counts in it are
     * what the user wants on the progress line and the class name is not.
     *
     * It is written with substr rather than a pattern. The prefix is a fixed,
     * self-inflicted shape, and a regex here would be a second place to get the bracket
     * choice wrong.
     *
     * @param Result<int> $result
     */
    private static function summarize(Result $result): string
    {
        $message = ReaderMessage::of($result);

        if (str_starts_with($message, '[')) {
            $close = strpos($message, ']');
            if ($close !== false) {
                $message = ltrim(substr($message, $close + 1));
            }
        }

        return $message === '' ? 'done.' : $message;
    }
}
