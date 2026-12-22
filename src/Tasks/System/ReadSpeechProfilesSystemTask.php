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
use App\MediaProcessing\Subtitles\Speech\SpeechChecks;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckWords;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileAsks;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileFileRead;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileRead;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileRefusal;
use App\MediaProcessing\Subtitles\Speech\SpeechProfiles;
use App\Realtime\Mercure\Events\SpeechReadProgressEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Execution\BackgroundTaskRoom;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Jobs\ActiveLibraryScans;
use App\Tasks\SubtitleChecks\SpeechCheckFollowUp;
use Closure;
use Override;

/**
 * Read Audio for Subtitle Checks: reads the speech profile of each video something asked for
 * through {@see SpeechProfiles::ask()}, one video at a time, the latest ask first, and keeps it for
 * the subtitle syncs that line a subtitle up with the speech, and runs each check of a subtitle
 * against the audio that {@see SpeechChecks} keeps waiting once its video's profile is kept.
 *
 * The checks whose profile is kept already run first, because each takes about a second and
 * reads no video, and the checks of each video run as soon as its profile is read, so a person
 * who asked sees the answer without waiting for the other videos. {@see SpeechCheckFollowUp}
 * then draws the rows and the steps that wait on them again.
 *
 * {@see \App\Tasks\SubtitleChecks\ReadSpeechProfilesDuty} starts it while an ask waits. Each read decodes one audio track of
 * the whole video through FFmpeg, which reads the whole file from its drive, so it reads nothing
 * while a library scan runs or waits: a scan that starts ends the read under way, whose ask
 * waits for the next run, and the next run goes on after the scan. A cancel ends the read under
 * way the same way, and so does another run on a server whose memory holds one, as
 * {@see BackgroundTaskRoom} decides. After a run that read a profile, the profiles past Most Space for Audio
 * Readings go, the least recently used first. While New Subtitles is off a run first takes away the
 * asks that only a setting made, so it reads only what a person asked for.
 *
 * A check of a track inside a video starts the extraction of the video's tracks when none is kept,
 * and the run waits for those extractions at its end and runs each check as its extraction ends,
 * for as long as one ends at least every {@see SettingsRegistry::NEW_SUBTITLES_READ_EXTRACTION_WAIT_SECONDS},
 * as Read New Subtitles does, so the check is settled in this run and no later run is started
 * only to look at it again.
 *
 * While FFmpeg reads a video, the video's {@see MercureTopics::speechChecks()} topic hears how many
 * whole minutes of the track are read, at most every
 * {@see SettingsRegistry::SPEECH_PROFILE_READ_PROGRESS_SECONDS}, so a Sync to Audio step that
 * waits on a long film says how far the read got.
 */
final readonly class ReadSpeechProfilesSystemTask implements ExecutableTask
{
    private Closure $pause;

    /**
     * @param (Closure(int): void)|null $pause How the run waits that many seconds for an extraction, which a test replaces.
     */
    public function __construct(
        private SpeechProfileAsks $asks,
        private SpeechProfileFileRead $fileRead,
        private SpeechProfiles $profiles,
        private SpeechChecks $checks,
        private SpeechCheckFollowUp $followUp,
        private ActiveLibraryScans $scans,
        private BackgroundTaskRoom $room,
        private MonotonicClock $clock,
        private RunOptions $runOptions,
        private ResultHandler $resultHandler,
        private MercurePublisher $publisher,
        ?Closure $pause = null,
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
            return Result::dryRunNoOp(NameMark::fromStars('*Read Audio for Subtitle Checks* reads nothing during a dry run.'));
        }
        if (!$this->checks->asksByItself()) {
            // An ask a setting made before New Subtitles was turned off reads nothing.
            $this->checks->dropSettingAsks()->log($this->resultHandler, __METHOD__);
        }
        $owed = $this->asks->owedCount()->log($this->resultHandler, __METHOD__);
        $total = $owed->isSuccess() ? $owed->getValue() : 0;
        $reporter->emit('running', 1, sprintf('Reading the audio of %s.', CountFormatter::withNoun($total, 'video', 'videos')), null, 'info');

        $read = 0;
        /** @var list<SpeechProfileRefusal|null> $refused why each video was not read */
        $refused = [];
        [$checked, $extracting] = $this->runChecks($context, $reporter);
        $stopped = '';
        /** @var array<string, true> $seen the asks this run took, so one it could not settle is not taken again */
        $seen = [];
        while ($stopped === '') {
            $stopped = $this->stopReason($context, $reporter);
            if ($stopped !== '') {
                break;
            }
            $next = $this->asks->next()->log($this->resultHandler, __METHOD__);
            if ($next->isFailure()) {
                return Result::databaseFailure('The videos whose audio is asked for could not be listed.')
                    ->withCategory(LogCategory::forClass(self::class))->withCause($next);
            }
            $ask = $next->getValue();
            // An ask is the one taken before only with the same time and audio track, because a
            // person can ask for another track in the second a read began.
            $taken = $ask === null ? '' : $ask->mediaFileId . '|' . $ask->askedAt . '|' . ($ask->audioStream ?? '');
            if ($ask === null || isset($seen[$taken])) {
                break;
            }
            $seen[$taken] = true;

            $outcome = $this->fileRead->read($ask, $this->stopWatch($context, $reporter), $this->progressOf($ask->mediaFileId))->log($this->resultHandler, __METHOD__);
            if ($outcome->isFailure()) {
                return Result::databaseFailure('A speech profile could not be kept.')->withCategory(LogCategory::forClass(self::class))->withCause($outcome);
            }
            $answer = $outcome->getValue();
            $done = $answer->outcome;
            if ($done === SpeechProfileRead::STOPPED) {
                // FFmpeg was ended for a cancel, a scan, or the last of the memory, so the ask waits for the next run.
                $stopped = $this->stopReason($context, $reporter, true);
                $stopped = $stopped === '' ? 'canceled' : $stopped;
            }
            $read += $done === SpeechProfileRead::READ ? 1 : 0;
            if ($done === SpeechProfileRead::REFUSED) {
                $refused[] = $answer->refusal;
            }
            if ($done === SpeechProfileRead::READ || $done === SpeechProfileRead::REFUSED) {
                [$ran, $extracting] = $this->runChecks($context, $reporter);
                $checked += $ran;
            }
            $taken = count($seen);
            $reporter->systemCount($taken, max($taken, $total));
            $reporter->emit('running', min(95, max(1, intdiv($taken * 95, max(1, $total)))), 'Reading the audio of the videos.', null, 'info');
        }
        if ($stopped === '' && $extracting > 0) {
            [$ran, $stopped] = $this->waitForExtractions($extracting, $context, $reporter);
            $checked += $ran;
        }
        if ($read > 0) {
            $this->profiles->prune(time())->log($this->resultHandler, __METHOD__);
        }

        $sofar = $read === 0 ? 'before reading the audio of any video' : 'after reading the audio of ' . CountFormatter::withNoun($read, 'video', 'videos');
        $notRead = SpeechCheckWords::videosNotRead($refused);
        if ($stopped === 'canceled') {
            return Result::noOp(trim(NameMark::fromStars('*Read Audio for Subtitle Checks* was canceled ') . $sofar . '. The next run reads the rest. ' . $notRead), LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
        }
        $checks = $checked === 0 ? '' : 'Checked ' . CountFormatter::withNoun($checked, 'subtitle', 'subtitles') . ' against the audio.';
        // The videos whose audio was read are the run's count, which the results bar shows. The
        // subtitles checked against it and the videos refused stay here, because they count other
        // things, and the refusals name each reason with its count.
        $paused = match ($stopped) {
            'scan' => 'Paused for a library scan. The next run goes on after the scan.',
            'memory' => BackgroundTaskRoom::PAUSED,
            default => '',
        };
        $message = trim($paused . ' ' . $checks . ' ' . $notRead);
        $message = preg_replace('/\s{2,}/', ' ', $message) ?? $message;
        // A run that found nothing to do is not notable, as a quiet run of Get Recent Changes from
        // Managers and Servers is, so it adds no row to the Events page and raises no notification.
        $notable = $stopped !== '' || $read > 0 || $refused !== [] || $checked > 0;

        // A pause before the first read counts nothing, because "No changes needed" would hide the pause.
        $outcome = new SystemTaskOutcome($message, $notable, count: $stopped !== '' && $read === 0 ? null : SystemTaskCount::all($read, 'video', 'videos', 'read'));

        return Result::successWithObject($outcome, $outcome->terminalMessage(), $notable ? LogLevel::Info : LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Runs the checks against the speech whose profile is kept now, and draws again what waits
     * on them. It answers how many it ran, and how many wait for their track to be extracted.
     *
     * One batch takes at most {@see SpeechChecks::RUN_BATCH} checks, so while a batch settles that
     * many and what waits changed, it takes the next, because a backlog left for the next run
     * would wait for the background runner to start the task again, a minute or more each time.
     *
     * @return array{int, int}
     */
    private function runChecks(TaskExecutionContext $context, TaskProgressReporter $reporter): array
    {
        $ran = 0;
        $extracting = 0;
        $before = $this->checks->owedState()->log($this->resultHandler, __METHOD__);
        while (true) {
            $batch = $this->checks->runOwed(fn(): bool => $this->stopReason($context, $reporter) !== '')->log($this->resultHandler, __METHOD__);
            if ($batch->isFailure()) {
                return [$ran, $extracting];
            }
            $run = $batch->getValue();
            $this->followUp->after($run->settled);
            $ran += count($run->settled);
            $extracting = $run->extracting;
            $after = $this->checks->owedState()->log($this->resultHandler, __METHOD__);
            // A batch whose answers were not kept, because each check was asked for again, leaves
            // what waits as it was, and taking it again would never end.
            if (count($run->settled) < SpeechChecks::RUN_BATCH || $this->stopReason($context, $reporter) !== ''
                || $before->isFailure() || $after->isFailure() || $after->getValue() === $before->getValue()) {
                return [$ran, $extracting];
            }
            $before = $after;
        }
    }

    /**
     * Waits for the extractions the checks started and runs each check as its extraction ends,
     * for as long as one ends at least every {@see SettingsRegistry::NEW_SUBTITLES_READ_EXTRACTION_WAIT_SECONDS}.
     * It answers how many checks it ran, and why the run stops when a cancel or a library scan
     * ended the wait. A check whose extraction has not ended then waits for the next run.
     *
     * @return array{int, string}
     */
    private function waitForExtractions(int $extracting, TaskExecutionContext $context, TaskProgressReporter $reporter): array
    {
        $reporter->writeNextLine();
        $reporter->emit('running', 96, sprintf('Waiting for the tracks of %s to be extracted.', CountFormatter::withNoun($extracting, 'subtitle', 'subtitles')), null, 'info');
        $checked = 0;
        $until = $this->clock->now() + SettingsRegistry::NEW_SUBTITLES_READ_EXTRACTION_WAIT_SECONDS;
        while ($extracting > 0 && $this->clock->now() < $until) {
            ($this->pause)(SettingsRegistry::NEW_SUBTITLES_READ_EXTRACTION_LOOK_SECONDS);
            $stopped = $this->stopReason($context, $reporter);
            if ($stopped !== '') {
                return [$checked, $stopped];
            }
            [$ran, $still] = $this->runChecks($context, $reporter);
            $checked += $ran;
            if ($ran > 0) {
                // An extraction ended, so more are under way, and the wait starts again.
                $until = $this->clock->now() + SettingsRegistry::NEW_SUBTITLES_READ_EXTRACTION_WAIT_SECONDS;
            }
            $extracting = $still;
        }

        return [$checked, ''];
    }

    /**
     * What a read asks while FFmpeg runs: whether the run is canceled, a library scan started, or
     * the memory is nearly gone, which it looks up at most every {@see SettingsRegistry::SPEECH_PROFILE_READ_STOP_LOOK_SECONDS}.
     *
     * @return \Closure(): bool
     */
    private function stopWatch(TaskExecutionContext $context, TaskProgressReporter $reporter): \Closure
    {
        $lastLook = $this->clock->now();

        return function () use ($context, $reporter, &$lastLook): bool {
            if ($this->clock->now() - $lastLook < SettingsRegistry::SPEECH_PROFILE_READ_STOP_LOOK_SECONDS) {
                return false;
            }
            $lastLook = $this->clock->now();

            return $this->stopReason($context, $reporter, true) !== '';
        };
    }

    /**
     * What a read tells while FFmpeg reads this video: how many seconds of the track are read and
     * how long it plays. It publishes the whole minutes read when they changed and
     * {@see SettingsRegistry::SPEECH_PROFILE_READ_PROGRESS_SECONDS} passed since the last update,
     * and the first update at once, so the step shows that the read began.
     *
     * @return \Closure(float, float|null): void
     */
    private function progressOf(int $mediaFileId): \Closure
    {
        $sentAt = null;
        $sentMinutes = -1;

        return function (float $readSeconds, ?float $totalSeconds) use ($mediaFileId, &$sentAt, &$sentMinutes): void {
            $minutes = (int) floor($readSeconds / 60);
            $total = $totalSeconds === null ? null : (int) ceil($totalSeconds / 60);
            if ($total !== null) {
                $minutes = min($minutes, $total);
            }
            $now = $this->clock->now();
            if ($minutes === $sentMinutes || ($sentAt !== null && $now - $sentAt < SettingsRegistry::SPEECH_PROFILE_READ_PROGRESS_SECONDS)) {
                return;
            }
            $sentAt = $now;
            $sentMinutes = $minutes;
            $this->publisher->publishEvent(MercureTopics::speechChecks($mediaFileId), new SpeechReadProgressEvent($mediaFileId, $minutes, $total))
                ->log($this->resultHandler, __METHOD__);
        };
    }

    /** Why the run stops now: `canceled`, `scan` while a library scan runs or waits, `memory` when another run needs it, or empty. */
    private function stopReason(TaskExecutionContext $context, TaskProgressReporter $reporter, bool $isMidFile = false): string
    {
        if ($reporter->isCancelRequested()) {
            return 'canceled';
        }
        $active = $this->scans->any()->log($this->resultHandler, __METHOD__);

        if ($active->isSuccess() && $active->getValue() === true) {
            return 'scan';
        }
        $run = [$context->getTaskKey(), $context->getJobId(), $context->getOrigin()];
        $mustEnd = $isMidFile ? $this->room->mustEndMidFile(...$run) : $this->room->mustEnd(...$run);

        return $mustEnd ? 'memory' : '';
    }
}
