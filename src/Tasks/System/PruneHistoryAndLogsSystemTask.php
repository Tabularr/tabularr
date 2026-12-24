<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Auth\LoginAttemptPruner;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionReach;
use App\Connections\Registry\ConnectionsNotRead;
use App\Core\Database\Changes\SharedCounts;
use App\Core\Database\PlannerStatisticsRefresher;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaManager\MediaManagerFilenameLayoutSources;
use App\MediaManager\SeriesTypes\SeriesTypes;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonRepository;
use App\MediaProcessing\Subtitles\Ocr\OcrReadingStore;
use App\MediaProcessing\Subtitles\Speech\AudioReadingSpace;
use App\MediaProcessing\Subtitles\Speech\SpeechChecks;
use App\MediaProcessing\Subtitles\Speech\SpeechProfiles;
use App\MediaProcessing\Subtitles\Waveform\WaveformStore;
use App\MediaServer\ProviderSetup\ProviderRequestLog;
use App\MetadataProvider\MetadataProviderExpiry;
use App\MetadataProvider\MetadataProviderImageExpiry;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\StepStages;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Housekeeping\EventsPruner;
use App\Tasks\Housekeeping\JobsPruner;
use App\Tasks\Housekeeping\LogFilePruner;
use App\Tasks\Housekeeping\MediaInfoHistoryPruner;
use App\Tasks\Housekeeping\NfoRowSweeper;
use App\Tasks\Housekeeping\SharedStringSweeper;
use App\Tasks\Housekeeping\TaskHistoryPruner;
use App\Tasks\Housekeeping\UnlinkedPeopleSweeper;
use Override;

/**
 * The one recurring housekeeping task. Each unit of work stays a separate service with its
 * own settings and its own tests. This runner only sequences them and reports progress, so
 * adding the next small chore means adding a step here rather than another task, another
 * schedule row and another line in Settings, Schedules.
 *
 * The steps run in order, cheapest first, and each pruning step is independently switchable
 * through its own settings.
 * {@see TaskHistoryPruner} prunes per-run bulk in runtime.db, under `tasks.prune.*`.
 * {@see EventsPruner} prunes event-history rows in runtime.db, under
 * `events.retention_days`.
 * {@see SubtitleComparisonRepository::prune()} deletes the timing comparisons of the New Subtitles
 * page made more than {@see SubtitleComparisonRepository::KEEP_DAYS} days ago in runtime.db, except
 * those of the subtitles the page still lists.
 * {@see SpeechProfiles::prune()} drops the speech profiles in runtime.db that Audio Reading Retention
 * no longer keeps, under `speech_profiles.keep_days`, and {@see WaveformStore::prune()} the waveforms
 * of the Edit step under the same setting, in the same step, because both are readings of a video's
 * sound. {@see AudioReadingSpace::prune()} then holds the two together to Most Space for Audio
 * Readings, `speech_profiles.max_mb`, the least recently used of either first.
 * {@see SpeechChecks::prune()} drops the checks of subtitles against the speech asked for longer ago
 * than `speech_profiles.keep_days`, and every check of a video that is gone.
 * {@see OcrReadingStore::prune()} deletes what Tesseract read of each image-based track that nobody
 * opened for half a year.
 * {@see SharedCounts::prune()} deletes the stored counts in runtime.db that nothing counted again
 * for `SettingsRegistry::SHARED_COUNT_KEEP_DAYS` days.
 * {@see JobsPruner} prunes terminal job metadata in the main database, under
 * `jobs.prune.*`.
 * {@see LogFilePruner} compresses rotated logs and deletes expired ones, under
 * `logging.retention_days`.
 * {@see LoginAttemptPruner} prunes expired login attempts in the main database, under
 * `SettingsRegistry::LOGIN_ATTEMPT_RETENTION_DAYS`.
 * {@see MediaInfoHistoryPruner} deletes the MediaInfo snapshots of replaced versions in the
 * main database, under `history.mediainfo_retention_days`.
 * {@see MetadataProviderExpiry} deletes metadata provider data fetched more than
 * `SettingsRegistry::METADATA_PROVIDER_KEEP_DAYS` ago, for every connection, enabled or not,
 * and merges those titles again.
 * {@see MetadataProviderImageExpiry} deletes the images, credits and people a metadata provider
 * supplied more than that long ago, for every connection, enabled or not.
 * {@see UnlinkedPeopleSweeper} deletes the people no credit has named for
 * `SettingsRegistry::UNLINKED_PERSON_GRACE_HOURS`.
 * {@see NfoRowSweeper} deletes what is stored of NFO files no library path reads any more.
 * {@see SharedStringSweeper} deletes the shared strings no row references, after the steps
 * above have deleted the rows that held them.
 * {@see MediaManagerFilenameLayoutSources} refreshes the Automatic naming layout of each
 * media manager type that has one, which are Sonarr's and Radarr's.
 * {@see SeriesTypes} fills the type of each series that has none, such as every series after the
 * update that began to keep it, and asks no Sonarr once each has one.
 * {@see PlannerStatisticsRefresher} rebuilds `sqlite_stat1` so the query planner sizes
 * tables from what they hold now. It runs last because it is the most expensive step, at
 * about 5.7 seconds on a 5.9 GB library, and because the steps above are what changed the
 * row counts it records.
 *
 * A failing step does not abort the rest. Every step runs, and the task ends failed only
 * when at least one of its own steps did. A media manager that did not answer the filename
 * layout step leaves the run completed with errors, because the run's own work was done, and
 * its message leads with which connections did not answer and why, through
 * {@see ConnectionsNotRead}. A connection the connection monitor holds unavailable is left out
 * of that step rather than asked. Nothing here touches media identity or the durable file-event
 * history, covered in docs/MEDIA_IDENTITY.md.
 *
 * The `maintenance` schedule triggers it.
 */
#[ReadsConnections]
class PruneHistoryAndLogsSystemTask implements ExecutableTask
{
    /** What the run did about one media manager whose layout it could not read, and about several. */
    private const string LAYOUT_ONE = 'its filename layout was not refreshed';
    private const string LAYOUT_MANY = 'their filename layouts were not refreshed';

    /** What the run did about one media manager whose series types it could not read, and about several. */
    private const string TYPES_ONE = 'the types of its series were not read';
    private const string TYPES_MANY = 'the types of their series were not read';

    public function __construct(
        private readonly TaskHistoryPruner  $taskHistoryPruner,
        private readonly EventsPruner       $eventsPruner,
        private readonly JobsPruner         $jobsPruner,
        private readonly LogFilePruner      $logFilePruner,
        private readonly LoginAttemptPruner  $loginAttemptPruner,
        private readonly MediaInfoHistoryPruner $mediaInfoHistoryPruner,
        private readonly MetadataProviderExpiry $metadataProviderExpiry,
        private readonly MetadataProviderImageExpiry $metadataProviderImageExpiry,
        private readonly UnlinkedPeopleSweeper $unlinkedPeopleSweeper,
        private readonly NfoRowSweeper $nfoRowSweeper,
        private readonly SharedStringSweeper $sharedStringSweeper,
        private readonly MediaManagerFilenameLayoutSources $filenameLayouts,
        private readonly SeriesTypes $seriesTypes,
        private readonly PlannerStatisticsRefresher $plannerStatisticsRefresher,
        private readonly ProviderRequestLog $plexProviderRequests,
        private readonly SubtitleComparisonRepository $subtitleComparisons,
        private readonly SharedCounts $sharedCounts,
        private readonly SpeechProfiles $speechProfiles,
        private readonly SpeechChecks $speechChecks,
        private readonly WaveformStore $waveformStore,
        private readonly AudioReadingSpace $audioReadingSpace,
        private readonly OcrReadingStore $ocrReadings,
        private readonly LoggerInterface     $logger,
        private readonly ResultHandler       $resultHandler,
        private readonly TaskDeadline $deadline,
        private readonly ConnectionReach $reach,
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

        $notRead = $this->reach->notRead();
        $typesNotRead = $this->reach->notRead();

        // Each entry pairs a label with a deferred call, so the work happens inside the
        // loop, where progress is reported, rather than while the array is built.
        // `did` names what the step cleaned up, for the closing sentence, when its count
        // is non-zero. Its absence marks a step whose count is not a removal. The layout
        // pull reports how many connections it refreshed, and rewriting the same layout
        // every tick would make every idle run look like it had news.
        /** @var list<array{label: string, did?: string, run: callable(): Result<int>}> $steps */
        $steps = [
            ['label' => 'Task history (runtime database)', 'did' => 'old task history', 'run' => fn(): Result => $this->taskHistoryPruner->run()],
            ['label' => 'Event history (runtime database)', 'did' => 'old events', 'run' => fn(): Result => $this->eventsPruner->run()],
            ['label' => 'Requests Plex made of the metadata provider (runtime database)', 'did' => 'old Plex provider requests', 'run' => fn(): Result => $this->plexProviderRequests->prune()],
            ['label' => 'Subtitle timing comparisons (runtime database)', 'did' => 'old subtitle timing comparisons', 'run' => fn(): Result => $this->subtitleComparisons->prune(time())],
            ['label' => 'Speech profiles and waveforms no longer kept (runtime database)', 'did' => 'old speech profiles and waveforms', 'run' => fn(): Result => $this->pruneAudioReadings(time())],
            ['label' => 'Checks against the audio no longer kept (runtime database)', 'did' => 'old checks against the audio', 'run' => fn(): Result => $this->speechChecks->prune(time())],
            ['label' => 'What Tesseract read of image-based subtitles, not opened for a while (runtime database)', 'did' => 'old readings of image-based subtitles', 'run' => fn(): Result => $this->ocrReadings->prune(time())],
            ['label' => 'Stored counts nothing counted again (runtime database)', 'did' => 'old stored counts', 'run' => fn(): Result => $this->sharedCounts->prune(time())],
            ['label' => 'Task metadata (main database)', 'did' => 'old task records', 'run' => fn(): Result => $this->jobsPruner->run()],
            ['label' => 'Log files', 'did' => 'old log files', 'run' => fn(): Result => $this->logFilePruner->run()],
            ['label' => 'Login attempts', 'did' => 'old sign-in attempts', 'run' => fn(): Result => $this->loginAttemptPruner->prune()],
            ['label' => NameMark::fromStars('*MediaInfo History* (main database)'), 'did' => 'old MediaInfo History', 'run' => fn(): Result => $this->mediaInfoHistoryPruner->run()],
            ['label' => 'Metadata provider data (main database)', 'did' => 'expired metadata provider data', 'run' => fn(): Result => $this->metadataProviderExpiry->run()],
            ['label' => 'Metadata provider images and credits', 'did' => 'expired metadata provider images and credits', 'run' => fn(): Result => $this->metadataProviderImageExpiry->run()],
            ['label' => 'People with no credit (main database)', 'did' => 'people no credit named', 'run' => fn(): Result => $this->unlinkedPeopleSweeper->run()],
            ['label' => 'NFO files not read any more (main database)', 'did' => 'NFO files not read any more', 'run' => fn(): Result => $this->nfoRowSweeper->run()],
            ['label' => 'Unused shared strings (main database)', 'did' => 'unused overviews and encoder settings', 'run' => fn(): Result => $this->sharedStringSweeper->run()],
            ['label' => 'Naming Formats', 'run' => fn(): Result => $this->pullFilenameLayouts($notRead)],
            ['label' => 'Series types', 'run' => fn(): Result => $this->seriesTypes->fillOwed($this->reach, $typesNotRead, $notRead)],
            // This step has no `did`. Its count is index rows recorded rather than rows
            // removed, and a refresh that changed nothing is not news the closing sentence
            // should carry.
            ['label' => 'Query planner statistics', 'run' => fn(): Result => $this->plannerStatisticsRefresher->run()],
        ];

        $stages = StepStages::declare(array_column($steps, 'label'), $reporter);
        $reporter->emit('running', 5, NameMark::fromStars('Starting *Prune History and Logs*.'), null, 'info');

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

            $this->logger->verbose('Running maintenance step: ' . $step['label'], LogCategory::forClass(self::class));

            $result = ($step['run'])();
            $this->resultHandler->log($result, __METHOD__);

            $completed++;
            $percent = min(95, (int) (($completed / $total) * 95));
            // The step's line is written at once, because the next step calls nothing until it ends.
            $reporter->writeNextLine();

            if ($result->isFailure()) {
                $failures[] = $step['label'] . ' failed: ' . rtrim(self::summarize($result), '.') . '.';
                $stages->failed(rtrim(self::summarize($result), '.') . '.');
                $reporter->emit('running', $percent, $step['label'] . ' failed: ' . self::summarize($result), null, 'error');
                continue;
            }
            if ($step['label'] === 'Naming Formats' && !$notRead->isEmpty()) {
                $stages->failed('The filename layouts of ' . ListWords::joined($notRead->names()) . ' were not refreshed, because ' . (count($notRead->names()) === 1 ? 'it' : 'they') . ' could not be read.');
                $reporter->emit('running', $percent, $notRead->sentences(self::LAYOUT_ONE, self::LAYOUT_MANY), null, 'warning');
                continue;
            }

            if ($step['label'] === 'Series types' && !$typesNotRead->isEmpty()) {
                $stages->failed('The types of the series in ' . ListWords::joined($typesNotRead->names()) . ' were not read.');
                $reporter->emit('running', $percent, $typesNotRead->sentences(self::TYPES_ONE, self::TYPES_MANY), null, 'warning');
                continue;
            }

            if ($result->getValue() > 0 && isset($step['did'])) {
                $did[] = $step['did'];
            }
            isset($step['did']) && $result->getValue() === 0
                ? $stages->leftOut('')
                : $stages->done(isset($step['did']) ? CountFormatter::format($result->getValue()) . ' cleaned up' : '');
            $reporter->emit('running', $percent, $step['label'] . ': ' . self::summarize($result), null, 'info');
        }

        // Name what was cleaned up rather than that the steps ran. This sentence is the
        // task monitor's closing line, the dashboard's "Last:" line and the event history's
        // row. An hourly tick that pruned nothing is not notable, which is what keeps it
        // out of that history. The connections that did not answer lead it, so the part of
        // the line the Tasks row shows before it is cut names them.
        $cleaned = $did === []
            ? NameMark::fromStars('*Prune History and Logs* found nothing to clean up.')
            : NameMark::fromStars('*Prune History and Logs* cleaned up ') . ListWords::joined($did) . '.';
        $connections = trim($notRead->sentences(self::LAYOUT_ONE, self::LAYOUT_MANY) . ' ' . $typesNotRead->sentences(self::TYPES_ONE, self::TYPES_MANY));
        $allRead = $notRead->isEmpty() && $typesNotRead->isEmpty();

        if ($failures !== []) {
            $message = trim($connections . ' ' . implode(' ', $failures) . ' ' . ($did === [] ? '' : $cleaned));
            $reporter->emit('failed', 100, $message, null, 'error');
            return Result::runtimeFailure($message)->withCategory(LogCategory::forClass(self::class));
        }

        $message = trim($connections . ' ' . $cleaned);

        return Result::successWithObject(
            new SystemTaskOutcome($message, $did !== [] || !$allRead, withErrors: !$allRead, onlyOutages: $this->reach->onlyOutages($notRead, $typesNotRead)),
            $message,
            $did !== [] || !$allRead ? LogLevel::Info : LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Refreshes the Automatic naming formats of each media manager type from its first usable
     * connection, and counts the media managers it refreshed them from. A connection the connection monitor holds unavailable is left out, and one
     * that does not answer is added to `$notRead`, so neither fails the step, which fails only
     * for a fault of its own, such as a layout it could not save.
     *
     * @return Result<int>
     */
    private function pullFilenameLayouts(ConnectionsNotRead $notRead): Result
    {
        $pulled = 0;
        $failures = [];
        foreach ($this->filenameLayouts->types() as $type) {
            $source = $this->filenameLayouts->forType($type);
            $connection = $source?->automaticConnection($type);
            if ($source === null || $connection === null || $this->reach->heldUnavailable($connection, $notRead)) {
                continue;
            }
            $result = $source->pullIfAutomatic($type);
            $this->resultHandler->log($result, __METHOD__);
            $failure = $result->isFailure() ? ConnectionFailure::of($result) : null;
            if ($failure !== null) {
                $notRead->failed($connection, $failure);
                continue;
            }
            if ($result->isFailure()) {
                $failures[] = ReaderMessage::of($result);
                continue;
            }
            if ($result->isSuccess()) {
                $pulled++;
            }
        }

        if ($failures !== []) {
            return Result::runtimeFailure(implode(' ', $failures))->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt(
            $pulled,
            NameMark::fromStars('Refreshed the *Automatic* formats from ') . CountFormatter::withNoun($pulled, 'media manager', 'media managers') . '.',
            $pulled > 0 ? LogLevel::Info : LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * A step's own message, minus its `[ClassName]` log prefix. The counts in it are what
     * the user wants on the progress line and the class name is not.
     *
     * @param Result<int> $result
     */
    private static function summarize(Result $result): string
    {
        $message = (string) preg_replace('/^\[[^\]]+\]\s*/', '', ReaderMessage::of($result));

        return $message === '' ? 'done.' : $message;
    }

    /**
     * Drops the speech profiles and the waveforms that Audio Reading Retention and Most Space for
     * Audio Readings no longer keep.
     *
     * @return Result<int> How many it dropped.
     */
    private function pruneAudioReadings(int $now): Result
    {
        $profiles = $this->speechProfiles->prune($now);
        if ($profiles->isFailure()) {
            return $profiles;
        }
        $waveforms = $this->waveformStore->prune($now)->log($this->resultHandler, __METHOD__);
        if ($waveforms->isFailure()) {
            return $waveforms;
        }
        $space = $this->audioReadingSpace->prune()->log($this->resultHandler, __METHOD__);
        if ($space->isFailure()) {
            return $space;
        }

        $dropped = $profiles->getValue() + $waveforms->getValue() + $space->getValue();

        return Result::successWithInt($dropped, 'Dropped ' . CountFormatter::withNoun($dropped, 'speech profile or waveform', 'speech profiles and waveforms') . '.', LogLevel::Debug);
    }
}
