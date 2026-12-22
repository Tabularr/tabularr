<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\ChangedRows;
use App\Library\Merge\MetadataMergeService;
use App\MetadataProvider\EpisodeMap\EpisodeMapBuilder;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\Realtime\Mercure\Events\TitleTagsChangedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Execution\BackgroundTaskRoom;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Jobs\ActiveLibraryScans;
use Override;

/**
 * Matches every series again whose episode map an earlier version of the matcher built, which is
 * every series after an update that raised {@see EpisodeMapBuilder::VERSION}, so its Episode
 * Matching card, its media server cells, its warnings, and the Bulk Delete Guard show what the
 * matcher of this version answers. {@see RebuildEpisodeMatchesDuty} starts it by itself.
 *
 * A map's key starts with the version of the matcher that built it, see
 * {@see EpisodeMapBuilder::keyMark()}, so the series to match again are found by their keys, and a
 * series whose map this matcher built, by a merge or by an earlier run, is not among them. That is
 * also why a run that a restart, Stop, its time limit, or a library scan ended is taken up by the
 * next run where it ended, and why a run with nothing to do ends at once.
 *
 * It works from what Tabularr stores and asks no provider or server anything. It takes
 * {@see SettingsRegistry::REBUILD_EPISODE_MATCHES_SERIES_PER_STEP} series at a time, which a test
 * makes smaller: it builds each
 * series' map again, which tells how many of its matches changed, and then merges the series as a
 * scan merges a series, so the change reaches its episodes' details, its next episode, the episodes
 * the Bulk Delete Guard holds, and the rows of open pages. Each step is a few short writes, so a
 * page that writes meanwhile waits no longer than one of them, and the run ends before the next step
 * as soon as a library scan runs or waits, so the scan has the database to itself and the next run
 * goes on after it. On a server whose memory holds one run, another run ends it the same way, as
 * {@see BackgroundTaskRoom} decides.
 */
class RebuildEpisodeMatchesSystemTask implements ExecutableTask
{
    public function __construct(
        private readonly EpisodeMapRepository $maps,
        private readonly EpisodeMapBuilder $builder,
        private readonly MetadataMergeService $merge,
        private readonly ActiveLibraryScans $scans,
        private readonly BackgroundTaskRoom $room,
        private readonly TaskDeadline $deadline,
        private readonly ChangedRowsAnnouncer $announcer,
        private readonly MercurePublisher $mercure,
        private readonly ResultHandler $resultHandler,
        private readonly int $seriesPerStep = SettingsRegistry::REBUILD_EPISODE_MATCHES_SERIES_PER_STEP,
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
        $listed = $this->maps->seriesMatchedBefore($this->builder->keyMark(), 0, PHP_INT_MAX)->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure()) {
            return Result::databaseFailure('The series an earlier version of Tabularr matched could not be listed.')
                ->withCategory(LogCategory::forClass(self::class))->withCause($listed);
        }
        $series = $listed->getValue();
        $total = count($series);
        if ($total === 0) {
            $message = 'Every series was matched by this version of Tabularr already, so none was matched again.';

            $outcome = new SystemTaskOutcome($message, false, count: SystemTaskCount::all(0, 'series', 'series', 'changed'));

            return Result::successWithObject($outcome, $outcome->terminalMessage(), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $reporter->emit('running', 1, sprintf('Matching %s again.', CountFormatter::withNoun($total, 'series', 'series')), null, 'info');
        $changes = new ChangedRows();
        $done = $changedSeries = $changedMatches = $merged = 0;
        $stopped = '';
        foreach (array_chunk($series, max(1, $this->seriesPerStep)) as $step) {
            $stopped = $this->stopReason($context, $reporter);
            if ($stopped !== '') {
                break;
            }
            foreach ($step as $titleId) {
                $rebuilt = $this->builder->rebuild([$titleId])->log($this->resultHandler, __METHOD__);
                if ($rebuilt->isFailure()) {
                    return $this->failed($reporter, $rebuilt, $done, $total, $changes, $merged, $context);
                }
                if ($rebuilt->getValue() > 0) {
                    $changedSeries++;
                    $changedMatches += $rebuilt->getValue();
                }
            }
            // The merge builds the maps again too, and finds each as the step above left it.
            $written = $this->merge->mergeTitles($step, null, $changes)->log($this->resultHandler, __METHOD__);
            if ($written->isFailure()) {
                return $this->failed($reporter, $written, $done, $total, $changes, $merged, $context);
            }
            $merged += $written->getValue();
            $done += count($step);
            $reporter->systemCount($done, $total);
            $reporter->emit('running', max(1, min(99, intdiv(100 * $done, $total))), 'Matching the series again.', null, 'info');
        }
        $this->tellPages($context, $changes, $merged);

        $counts = self::counts($done, $changedMatches, $changedSeries);
        if ($stopped === 'limit') {
            $limit = $this->deadline->runLimitStop(
                'Rebuild Episode Matches',
                $done === 0 ? '' : sprintf('it matched %s of %s again', CountFormatter::format($done), CountFormatter::withNoun($total, 'series', 'series')),
                match (true) {
                    $done === 0 => '',
                    $changedMatches === 0 => 'No match changed.',
                    default => sprintf('%s of %s changed.', CountFormatter::withNoun($changedMatches, 'match', 'matches'), CountFormatter::withNoun($changedSeries, 'series', 'series')),
                },
            );
            if ($limit !== null) {
                return $limit;
            }
        }
        if ($stopped === 'canceled') {
            $reporter->emit('canceled', 100, sprintf(NameMark::fromStars('*Rebuild Episode Matches* was stopped after %s of %s: %s'), CountFormatter::format($done), CountFormatter::withNoun($total, 'series', 'series'), $counts), null, 'info');

            return Result::noOp('Canceled by user.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
        }
        // The series whose matches changed of those matched again are the run's count, which the
        // results bar shows. How many matches changed stays in the line, because it counts another thing.
        $line = $changedMatches === 0 ? '' : 'The changes reach ' . CountFormatter::withNoun($changedMatches, 'match', 'matches') . '.';
        $message = trim(match ($stopped) {
            'scan' => 'Paused for a library scan. The next run goes on after the scan. ',
            'memory' => BackgroundTaskRoom::PAUSED . ' ',
            default => '',
        } . $line);
        $outcome = new SystemTaskOutcome($message, $changedMatches > 0 || $merged > 0, count: new SystemTaskCount($changedSeries, $done, 'series', 'series', 'changed'));

        return Result::successWithObject($outcome, $outcome->terminalMessage(), LogLevel::Info)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What the series matched so far did, such as "10,888 series were matched again, and 2,980
     * matches of 82 series changed."
     */
    public static function counts(int $series, int $matches, int $changedSeries): string
    {
        $matched = CountFormatter::withNoun($series, 'series', 'series') . ($series === 1 ? ' was' : ' were') . ' matched again';

        return $matches === 0
            ? $matched . ', and no match changed.'
            : sprintf('%s, and %s of %s changed.', $matched, CountFormatter::withNoun($matches, 'match', 'matches'), CountFormatter::withNoun($changedSeries, 'series', 'series'));
    }

    /** Why the run ends before its next step: 'canceled', 'limit', 'scan', 'memory', or '' to go on. */
    private function stopReason(TaskExecutionContext $context, TaskProgressReporter $reporter): string
    {
        if ($reporter->isCancelRequested()) {
            return 'canceled';
        }
        if ($this->deadline->runLimitFailure() !== null) {
            return 'limit';
        }
        $scan = $this->scans->any()->log($this->resultHandler, __METHOD__);

        return match (true) {
            $scan->isSuccess() && $scan->getValue() => 'scan',
            $this->room->mustEnd($context->getTaskKey(), $context->getJobId(), $context->getOrigin()) => 'memory',
            default => '',
        };
    }

    /**
     * Ends a run whose step could not be read or written, after it told open pages of the series it
     * matched before, which stay matched, so the next run goes on with the series this one left.
     *
     * @param Result<mixed> $failure
     * @return Result<never>
     */
    private function failed(TaskProgressReporter $reporter, Result $failure, int $done, int $total, ChangedRows $changes, int $merged, TaskExecutionContext $context): Result
    {
        $this->tellPages($context, $changes, $merged);
        $reporter->emit('failed', 0, FailedRunLine::of(
            'Matching the series again',
            sprintf(
                '%s of %s %s matched again, and the rest keep the matches an earlier version of Tabularr made until Tabularr tries again in a while',
                CountFormatter::format($done),
                CountFormatter::withNoun($total, 'series', 'series'),
                $done === 1 ? 'was' : 'were',
            ),
            'Rebuild Episode Matches',
            $failure,
        ), null, 'error');

        return Result::databaseFailure($failure->getMessage())->withCategory(LogCategory::forClass(self::class))->withCause($failure);
    }

    /** Tells open pages which rows the merges changed, as a sync task and Rebuild Title Metadata do. */
    private function tellPages(TaskExecutionContext $context, ChangedRows $changes, int $merged): void
    {
        $this->announcer->announce($context->getJobId(), $changes);
        if ($merged > 0) {
            $this->mercure->publishEvent(MercureTopics::titleTags(), TitleTagsChangedEvent::forCatalog())->log($this->resultHandler, __METHOD__);
        }
    }
}
