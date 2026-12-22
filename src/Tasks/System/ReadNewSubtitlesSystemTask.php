<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\Cli\RunOptions;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleAlertRepository;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReads;
use App\MediaProcessing\Subtitles\Checks\NewSubtitlesNotifier;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFactsService;
use App\Tasks\Execution\BackgroundTaskRoom;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Jobs\ActiveLibraryScans;
use Closure;
use Override;

/**
 * Read New Subtitles: reads the subtitles of the New Subtitles page whose alerts are not known
 * yet, so the page draws every row's alerts before a person opens it, and the Alerts filter
 * finds every row by them.
 *
 * {@see ReadNewSubtitlesDuty} starts it once a subtitle is listed, whatever listed it. It takes the
 * rows a batch of {@see SettingsRegistry::NEW_SUBTITLES_READ_BATCH} at a time, newest first, the
 * rows that wait before the checked and the ignored ones, and hands each batch to
 * {@see NewSubtitleReads}, which reads them as the page's own read does and keeps their kinds of
 * alert. Before them it reads the languages of the VobSub files that were listed before the page
 * named every language of one. Each batch is read from the database when its turn comes, so a run holds one batch
 * whatever the number of rows. After each batch the open pages draw the rows it read again.
 *
 * It reads no subtitle while a library scan runs or waits, as Read Detailed MediaInfo does not:
 * a scan that starts ends the run between two batches, and the next run goes on after the scan. On
 * a server whose memory holds one run, another run ends it the same way, as
 * {@see BackgroundTaskRoom} decides.
 * A track whose cues need its video's tracks extracted starts that extraction, as the page does,
 * and the run waits for those extractions at its end, reading each track as its extraction ends,
 * for as long as one ends at least every {@see SettingsRegistry::NEW_SUBTITLES_READ_EXTRACTION_WAIT_SECONDS},
 * because a library's first rows can wait on hundreds of videos. A track whose extraction has not
 * ended then is not kept, so it stays owed a read, and the next run reads it.
 */
final readonly class ReadNewSubtitlesSystemTask implements ExecutableTask
{
    /** The most rows a run waits on an extraction for, so a run holds a bounded list of them. */
    private const int WAITING_ROWS = 1_000;

    private Closure $pause;

    /**
     * @param (Closure(int): void)|null $pause How the run waits that many seconds for an extraction, which a test replaces.
     */
    public function __construct(
        private NewSubtitleAlertRepository $alerts,
        private SubtitleChecks $checks,
        private NewSubtitleReads $reads,
        private SubtitleContentFactsService $facts,
        private NewSubtitlesNotifier $notifier,
        private ActiveLibraryScans $scans,
        private BackgroundTaskRoom $room,
        private MonotonicClock $clock,
        private RunOptions $runOptions,
        private ResultHandler $resultHandler,
        ?Closure $pause = null,
        private int $batch = SettingsRegistry::NEW_SUBTITLES_READ_BATCH,
    ) {
        $this->pause = $pause ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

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
        if ($this->runOptions->isDryRun()) {
            return Result::dryRunNoOp(NameMark::fromStars('*Read New Subtitles* reads nothing during a dry run.'));
        }
        $rulesKey = $this->facts->rulesKey();
        $this->alerts->forgetStale($rulesKey)->log($this->resultHandler, __METHOD__);
        // First the languages, because they decide which rows the page lists.
        $languages = $this->checks->readOwedLanguages(fn(): bool => $this->stopReason($context, $reporter) === '')->log($this->resultHandler, __METHOD__);
        ['read' => $named, 'unread' => $unreadFiles] = $languages->isSuccess() ? $languages->getValue() : ['read' => [], 'unread' => 0];
        $namedLanguages = count($named);
        $this->notifier->subtitlesRead($named);
        $settings = $this->checks->settings();
        $owedCount = $this->alerts->owedCount($settings, $rulesKey)->log($this->resultHandler, __METHOD__);
        $total = $owedCount->isSuccess() ? $owedCount->getValue() : 0;
        $reporter->emit('running', 1, sprintf('Reading %s whose alerts are not known yet.', CountFormatter::withNoun($total, 'new subtitle', 'new subtitles')), null, 'info');

        $read = 0;
        $stopped = '';
        /** @var list<int> $waiting */
        $waiting = [];
        foreach ([true, false] as $waitingRows) {
            $before = PHP_INT_MAX;
            while ($stopped === '') {
                $stopped = $this->stopReason($context, $reporter);
                if ($stopped !== '') {
                    break;
                }
                $owed = $this->alerts->owedIds($settings, $rulesKey, $waitingRows, $before, $this->batch)->log($this->resultHandler, __METHOD__);
                if ($owed->isFailure()) {
                    return Result::databaseFailure('The new subtitles whose alerts are not known could not be listed.')
                        ->withCategory(LogCategory::forClass(self::class))->withCause($owed);
                }
                $ids = $owed->getValue();
                if ($ids === []) {
                    break;
                }
                $before = min($ids);
                $pending = $this->readBatch($ids);
                foreach ($pending as $id) {
                    if (count($waiting) < self::WAITING_ROWS) {
                        $waiting[] = $id;
                    }
                }
                $read += count($ids);
                $reporter->systemCount($read, max($read, $total));
                $reporter->emit('running', min(89, max(1, intdiv($read * 90, max(1, $total)))), 'Reading the new subtitles.', null, 'info');
            }
        }
        if ($stopped === '' && $waiting !== []) {
            $stopped = $this->waitForExtractions($waiting, $context, $reporter);
        }

        $counts = CountFormatter::withNoun($read, 'new subtitle', 'new subtitles');
        if ($stopped === 'canceled') {
            return Result::noOp(NameMark::fromStars('*Read New Subtitles* was canceled after ') . $counts . '. The next run reads the rest.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
        }
        // The subtitles read are the run's count, which the results bar shows, so the line says only
        // what else happened: a pause, the VobSub languages named, and the files that did not open.
        $message = match (true) {
            $stopped === 'scan' => 'Paused for a library scan. The next run goes on after the scan.',
            $stopped === 'memory' => BackgroundTaskRoom::PAUSED,
            $read > 0 => '',
            $namedLanguages > 0 => 'Tabularr named the languages of ' . CountFormatter::withNoun($namedLanguages, 'VobSub subtitle', 'VobSub subtitles') . '.',
            default => '',
        };
        if ($unreadFiles > 0) {
            $message = trim($message . ' Tabularr could not open ' . CountFormatter::withNoun($unreadFiles, 'VobSub file', 'VobSub files') . ' for ' . ($unreadFiles === 1 ? 'its' : 'their') . ' languages, so the page shows the language in the file name.');
        }
        // A pause before the first read, and a run that only named VobSub languages, count nothing,
        // because "No changes needed" would hide the pause or the languages it named.
        $outcome = new SystemTaskOutcome($message, count: $read === 0 && ($stopped !== '' || $namedLanguages > 0) ? null : SystemTaskCount::all($read, 'new subtitle', 'new subtitles', 'read'));

        return Result::successWithObject($outcome, $outcome->terminalMessage())->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Reads the rows of these ids and tells the open pages which of them it read, and answers the
     * ids of the rows that wait for an extraction.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    private function readBatch(array $ids): array
    {
        $listings = $this->checks->listingsByIds($ids)->log($this->resultHandler, __METHOD__);
        if ($listings->isFailure()) {
            return [];
        }
        $pending = $this->reads->readRows($listings->getValue());
        $this->notifier->subtitlesRead(array_values(array_diff($ids, $pending)));

        return $pending;
    }

    /**
     * Waits for the extractions the reads started and reads their rows as each ends, until none
     * waits, or until no extraction ended for a whole wait, when the rows still waiting stay for
     * the next run. A scan or a cancel ends the wait too.
     *
     * @param list<int> $waiting
     * @return string why the wait ended early, or empty
     */
    private function waitForExtractions(array $waiting, TaskExecutionContext $context, TaskProgressReporter $reporter): string
    {
        $reporter->writeNextLine();
        $reporter->emit('running', 90, sprintf('Waiting for the tracks of %s to be extracted.', CountFormatter::withNoun(count($waiting), 'subtitle', 'subtitles')), null, 'info');
        $until = $this->clock->now() + SettingsRegistry::NEW_SUBTITLES_READ_EXTRACTION_WAIT_SECONDS;
        while ($waiting !== [] && $this->clock->now() < $until) {
            ($this->pause)(SettingsRegistry::NEW_SUBTITLES_READ_EXTRACTION_LOOK_SECONDS);
            $stopped = $this->stopReason($context, $reporter);
            if ($stopped !== '') {
                return $stopped;
            }
            $still = [];
            foreach (array_chunk($waiting, max(1, $this->batch)) as $ids) {
                $still = [...$still, ...$this->readBatch($ids)];
            }
            if (count($still) < count($waiting)) {
                // An extraction ended, so more are under way, and the wait starts again.
                $until = $this->clock->now() + SettingsRegistry::NEW_SUBTITLES_READ_EXTRACTION_WAIT_SECONDS;
            }
            $waiting = $still;
        }

        return '';
    }

    /** Why the run stops now: `canceled`, `scan` while a library scan runs or waits, `memory` when another run needs it, or empty. */
    private function stopReason(TaskExecutionContext $context, TaskProgressReporter $reporter): string
    {
        if ($reporter->isCancelRequested()) {
            return 'canceled';
        }
        $active = $this->scans->any()->log($this->resultHandler, __METHOD__);

        return match (true) {
            $active->isSuccess() && $active->getValue() === true => 'scan',
            $this->room->mustEnd($context->getTaskKey(), $context->getJobId(), $context->getOrigin()) => 'memory',
            default => '',
        };
    }
}
