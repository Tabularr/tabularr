<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\FileUse\FileUseInspector;
use App\Library\FileUse\Probes\MtimeRecencyProbe;
use App\Library\Scanner\LongPathDirectoryIterator;
use App\MediaManager\MediaManagerRescanRequest;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Manage\AskConnectionsToRescan;
use Override;

/**
 * Queues Ask Connections to Rescan over the titles a scan found a changed file in that their
 * media manager did not list, and holds a title whose file is still in use until it settles.
 * It asks the media managers alone, because the scan tells the media servers itself.
 *
 * A media manager that rescans a copy in progress records the partial size, and Sonarr drops
 * the rows of the episodes not copied yet. With `tasks.default_check_file_use` on, the run has
 * Skip Files in Use on, so it rescans no title holding a file in use and hands that title back
 * through {@see queueHeld()}. The run waits for each rescan, then reads the titles again.
 *
 * A hold ends {@see SettingsRegistry::MEDIAMANAGER_RESCAN_HOLD_LIMIT_SECONDS} after the title
 * was first held, and its rescan is then sent whatever is in use. Each title is counted on its
 * own, in {@see MediaManagerRescanHoldRepository}.
 */
final class MediaManagerRescanLauncher implements MediaManagerRescanRequest
{
    /** Seconds a title waits for a file in use for a reason other than a recent write. */
    public const int OTHER_USE_WAIT_SECONDS = 1800;

    /** The least a held title waits, so a run that holds it again never requeues it in a tight loop. */
    public const int HELD_MIN_WAIT_SECONDS = 15;

    /** Seconds added past the hot window, so the run never lands on its last second. */
    private const int MARGIN_SECONDS = 2;

    /**
     * Seconds a modification time may lie ahead of the launch's clock and still be a write in
     * progress. A copy outlasts the inspection by at most this much, and a time further ahead is
     * clock skew, which the inspector reads as settled.
     */
    private const int CLOCK_SLACK_SECONDS = 60;

    public function __construct(
        private readonly TaskHandler      $taskHandler,
        private readonly TaskRegistry     $taskRegistry,
        private readonly FileUseInspector $fileUseInspector,
        private readonly Config           $config,
        private readonly LoggerInterface  $logger,
        private readonly MediaManagerRescanHoldRepository $holds,
        private readonly ResultHandler    $resultHandler,
    ) {}

    /**
     * @param list<string> $titlePaths
     * @return Result<mixed>
     */
    #[Override]
    public function queueRescan(array $titlePaths): Result
    {
        $titlePaths = $this->withoutJoined($titlePaths, RescanAsks::fromOptions($this->runOptions()));
        if ($titlePaths === []) {
            return Result::noOp('Each title already waits in a run of its own.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $launched = $this->taskHandler->launch($this->input($titlePaths));
        if ($launched->isSuccess()) {
            $this->queued($titlePaths, self::jobOf($launched));
        }

        return $launched;
    }

    /**
     * The run that already waits for the title with these asks, other than `$exceptJobId`, or
     * null when none does. A scan's ask for a title such a run holds joins that run, so one
     * wait stays one run.
     */
    public function runWaitingFor(string $titlePath, RescanAsks $asks, int $exceptJobId = 0): ?int
    {
        $waiting = $this->holds->waitingRuns([$titlePath], $asks, $exceptJobId)->log($this->resultHandler, __METHOD__);

        return $waiting->isSuccess() ? ($waiting->getValue()[PathNormalizer::normalize($titlePath)] ?? null) : null;
    }

    /**
     * Seconds until the run `$jobId` looks again, from its set start in the queue, or null when
     * the run holds no set time, such as one running now. A start already past answers 0.
     */
    public function startsIn(int $jobId, ?int $now = null): ?int
    {
        $start = $this->holds->queuedStart($jobId)->log($this->resultHandler, __METHOD__);
        $at = $start->isSuccess() ? $start->getValue() : null;

        return $at === null ? null : max(0, $at - ($now ?? time()));
    }

    /**
     * The titles no run waits for already. A title a run waits for joins it, and the log says
     * which run that is. The run that asks is left out, because a run that hands its waiting
     * titles on is about to end and must not join itself.
     *
     * @param list<string> $titlePaths
     * @return list<string>
     */
    private function withoutJoined(array $titlePaths, RescanAsks $asks): array
    {
        $waiting = $this->holds->waitingRuns($titlePaths, $asks, max(0, (int) getenv('TASK_JOB_ID')))->log($this->resultHandler, __METHOD__);
        if (!$waiting->isSuccess() || $waiting->getValue() === []) {
            return $titlePaths;
        }
        $left = [];
        foreach ($titlePaths as $titlePath) {
            $jobId = $waiting->getValue()[PathNormalizer::normalize($titlePath)] ?? null;
            if ($jobId === null) {
                $left[] = $titlePath;
                continue;
            }
            $this->logger->verbose(sprintf(
                'The rescan of %s joins task run #%d, which already waits for the title.',
                LogText::path($titlePath),
                $jobId,
            ), LogCategory::forClass(self::class));
        }

        return $left;
    }

    /**
     * The first path at or below `$titlePath` the inspector finds in use, folders included, or
     * null when none is.
     *
     * A move copies file by file and gives each finished file its source's modification time,
     * so a finished file reads settled while the next one has not started, and a file the scan
     * never indexed is in no run. Each file the copy starts updates its folder's modification
     * time, so the folder reads in use until the copy has been quiet for the hot window.
     */
    public function firstInUse(string $titlePath): ?string
    {
        return $this->inUseBelow($titlePath, firstOnly: true)?->firstPath();
    }

    /**
     * What holds the title back from its rescan: every path at or below `$titlePath` the
     * inspector finds in use, folders included, each with its verdict, or null when none is.
     * The run names them all, because one file in use holds the title while its other files
     * are free.
     */
    public function titleWait(string $titlePath): ?TitleWait
    {
        return $this->inUseBelow($titlePath, firstOnly: false);
    }

    /**
     * The walk behind {@see firstInUse()} and {@see titleWait()}. A folder that vanished or
     * cannot be read mid-walk ends it with what it found, and the rescan that follows reads
     * what is there.
     */
    private function inUseBelow(string $titlePath, bool $firstOnly): ?TitleWait
    {
        if (!is_dir(WindowsLongPath::forPhp($titlePath))) {
            return null;
        }
        $holds = [];
        $verdict = $this->fileUseInspector->inspect($titlePath);
        if ($verdict->isInUse()) {
            $holds[] = ['path' => $titlePath, 'folder' => true, 'verdict' => $verdict];
            if ($firstOnly) {
                return new TitleWait($titlePath, $holds);
            }
        }

        try {
            $walk = new \RecursiveIteratorIterator(
                LongPathDirectoryIterator::open($titlePath, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST,
            );
            foreach ($walk as $entry) {
                $path = $entry instanceof \SplFileInfo ? WindowsLongPath::fromPhp($entry->getPathname()) : '';
                if ($path === '') {
                    continue;
                }
                $verdict = $this->fileUseInspector->inspect($path);
                if (!$verdict->isInUse()) {
                    continue;
                }
                $holds[] = ['path' => $path, 'folder' => $entry instanceof \SplFileInfo && $entry->isDir(), 'verdict' => $verdict];
                if ($firstOnly) {
                    break;
                }
            }
        } catch (\UnexpectedValueException $e) {
            $this->logger->debug('The walk of ' . LogText::path($titlePath) . ' for a file in use stopped: ' . $e->getMessage(), LogCategory::forClass(self::class));
        }

        return $holds === [] ? null : new TitleWait($titlePath, $holds);
    }

    /**
     * Records that this run holds the title. A hold that cannot be recorded counts as one within
     * the limit.
     */
    public function hold(string $titlePath, RescanAsks $asks, ?int $now = null): MediaManagerRescanHold
    {
        $now ??= time();
        $since = $this->holds->hold($titlePath, $asks, (int) getenv('TASK_JOB_ID'), $now)->log($this->resultHandler, __METHOD__);
        if (!$since->isSuccess()) {
            return new MediaManagerRescanHold();
        }
        if ($since->getValue() === 0) {
            return new MediaManagerRescanHold(answered: true);
        }
        $held = $now - $since->getValue();

        return new MediaManagerRescanHold(pastLimit: $held >= SettingsRegistry::MEDIAMANAGER_RESCAN_HOLD_LIMIT_SECONDS ? $held : null);
    }

    /** Ends the title's holds, because it settled. The next hold counts from its own start. */
    public function endHold(string $titlePath): void
    {
        $this->holds->end($titlePath)->log($this->resultHandler, __METHOD__);
    }

    /** Marks the runs that wait for the title as the ones the rescan about to be sent at the limit answers. */
    public function sendingPastLimit(string $titlePath, RescanAsks $asks): void
    {
        $this->holds->sending($titlePath, $asks)->log($this->resultHandler, __METHOD__);
    }

    /** Ends the title's hold once its rescan was sent at the limit, or keeps it when it was not. */
    public function sentPastLimit(string $titlePath, RescanAsks $asks, bool $sent): void
    {
        ($sent ? $this->holds->answer($titlePath, $asks) : $this->holds->notSent($titlePath, $asks))->log($this->resultHandler, __METHOD__);
    }

    /**
     * Records that the run `$jobId` was queued with {@see runOptions()} for the titles. A launch can
     * fold into a run that waits already, and the rescan sent at the limit answers neither.
     *
     * @param list<string> $titlePaths
     */
    public function queued(array $titlePaths, int $jobId): void
    {
        $this->holds->queued($titlePaths, RescanAsks::fromOptions($this->runOptions()), $jobId)->log($this->resultHandler, __METHOD__);
    }

    /**
     * Queues again the titles a run held because a file was in use. A title waits until the
     * newest of its files leaves the hot window, or {@see OTHER_USE_WAIT_SECONDS} for a file in
     * use for another reason, such as playback. The two kinds go in separate runs, so a title a
     * finished copy held never waits behind one being played. A title whose paths read free by
     * now still waits {@see HELD_MIN_WAIT_SECONDS}, so a run that holds it again never requeues it
     * in a tight loop.
     *
     * A title whose hold reaches its limit before then is queued for that moment, in a run of its
     * own kind that starts at the earliest of them. A title already past it, whose rescan its
     * media manager did not take, waits {@see OTHER_USE_WAIT_SECONDS}.
     *
     * @param array<string, list<string>> $titles title path => the files the run deferred
     * @param array<string, bool> $options the connections the held run asked, which the next one asks too
     * @return Result<mixed> the first launch that failed, or the last one queued
     */
    public function queueHeld(array $titles, ?int $now = null, array $options = []): Result
    {
        $now ??= time();
        $asks = RescanAsks::fromOptions([...$this->runOptions(), ...$options]);
        $joined = $this->withoutJoined(array_map(strval(...), array_keys($titles)), $asks);
        $titles = array_intersect_key($titles, array_flip($joined));
        $held = $this->holds->heldSince(array_map(strval(...), array_keys($titles)), $asks)->log($this->resultHandler, __METHOD__);
        $since = $held->isSuccess() ? $held->getValue() : [];
        $groups = [];
        foreach ($titles as $title => $files) {
            $wait = $this->settlesIn($files, $now);
            $left = SettingsRegistry::MEDIAMANAGER_RESCAN_HOLD_LIMIT_SECONDS - ($now - ($since[(string) $title] ?? $now));
            if ($left <= 0) {
                $wait = self::OTHER_USE_WAIT_SECONDS;
            }
            $kind = match (true) {
                $left > 0 && $left < $wait => 'limit',
                $wait >= self::OTHER_USE_WAIT_SECONDS => 'other',
                default => 'write',
            };
            $groups[$kind]['wait'] = $kind === 'limit'
                ? min($groups[$kind]['wait'] ?? PHP_INT_MAX, max($left, self::HELD_MIN_WAIT_SECONDS))
                : max($groups[$kind]['wait'] ?? 0, $wait);
            $groups[$kind]['titles'][] = (string) $title;
        }

        $result = Result::noOp('No title was held.', LogLevel::Debug);
        foreach ($groups as ['wait' => $wait, 'titles' => $paths]) {
            $queued = $this->taskHandler->launchDelayed($this->input($paths, $options), $wait);
            if ($queued->isFailure()) {
                return $queued;
            }
            $this->holds->queued($paths, $asks, self::jobOf($queued))
                ->log($this->resultHandler, __METHOD__);
            $result = $queued;
        }

        return $result;
    }

    /**
     * The seconds until a run that holds the titles looks at them again: when the first of them
     * settles, as {@see queueHeld()} reckons it, or when the first reaches its limit, and never
     * sooner than {@see HELD_MIN_WAIT_SECONDS}. A title already past its limit, whose rescan its
     * media manager did not take, is tried again after {@see OTHER_USE_WAIT_SECONDS}.
     *
     * @param array<string, list<string>> $titles title path => the paths that hold it
     */
    public function looksAgainIn(array $titles, RescanAsks $asks, ?int $now = null): int
    {
        $now ??= time();
        $held = $this->holds->heldSince(array_map(strval(...), array_keys($titles)), $asks)->log($this->resultHandler, __METHOD__);
        $since = $held->isSuccess() ? $held->getValue() : [];
        $soonest = null;
        foreach ($titles as $title => $files) {
            $left = SettingsRegistry::MEDIAMANAGER_RESCAN_HOLD_LIMIT_SECONDS - ($now - ($since[(string) $title] ?? $now));
            $wait = $left <= 0 ? self::OTHER_USE_WAIT_SECONDS : min($this->settlesIn($files, $now), max($left, self::HELD_MIN_WAIT_SECONDS));
            $soonest = $soonest === null ? $wait : min($soonest, $wait);
        }

        return $soonest ?? self::HELD_MIN_WAIT_SECONDS;
    }

    /**
     * The seconds until the last of the paths settles, and never less than
     * {@see HELD_MIN_WAIT_SECONDS}.
     *
     * @param list<string> $files
     */
    private function settlesIn(array $files, int $now): int
    {
        $wait = self::HELD_MIN_WAIT_SECONDS;
        foreach ($files as $file) {
            $wait = max($wait, $this->waitFor($file, $now) ?? 0);
        }

        return $wait;
    }

    /** @param Result<mixed> $launched */
    private static function jobOf(Result $launched): int
    {
        return $launched->isSuccess() ? Cast::toInt(Cast::toStringKeyedArray($launched->getValue())['job_id'] ?? 0) : 0;
    }

    /**
     * The seconds until `$file` settles, or null when the inspector finds it free. A copy still
     * writing stamps the file after `$now` was read, and that write settles a whole hot window
     * later, so a modification time up to {@see CLOCK_SLACK_SECONDS} ahead counts as `$now`.
     */
    private function waitFor(string $file, int $now): ?int
    {
        $path = WindowsLongPath::forPhp($file);
        if (!file_exists($path) || !$this->fileUseInspector->inspect($file)->isInUse()) {
            return null;
        }

        clearstatcache(true, $path);
        $mtime = @filemtime($path);
        if ($mtime !== false && $mtime > $now && $mtime - $now <= self::CLOCK_SLACK_SECONDS) {
            $mtime = $now;
        }
        $remaining = $mtime === false ? 0 : MtimeRecencyProbe::secondsUntilSettled($mtime, $now);

        return $remaining > 0 ? $remaining + self::MARGIN_SECONDS : self::OTHER_USE_WAIT_SECONDS;
    }

    /**
     * @param list<string> $titlePaths
     * @param array<string, bool> $options
     * @return array<string, mixed>
     */
    private function input(array $titlePaths, array $options = []): array
    {
        return [
            'task_key'       => $this->taskRegistry->keyFor(AskConnectionsToRescan::class),
            'target_paths'   => $titlePaths,
            'trigger_source' => 'auto',
            'options'        => [...$this->runOptions(), ...$options],
        ];
    }

    /**
     * The options of a rescan the app starts by itself, which asks the media managers alone and has
     * Lidarr add no artist, because it would bring back one a person deleted there.
     * With `tasks.default_check_file_use` on the run has Skip Files in Use on, so it holds a
     * title whose file is still arriving. The task's own default leaves it off, so a person's
     * run rescans at once.
     *
     * @return array<string, bool>
     */
    public function runOptions(): array
    {
        return [
            AskConnectionsToRescan::ASK_MEDIA_SERVERS => false,
            AskConnectionsToRescan::ASKED_BY_TABULARR => true,
            ...($this->config->settingBool('tasks.default_check_file_use') ? ['check_file_use' => true] : []),
        ];
    }
}
