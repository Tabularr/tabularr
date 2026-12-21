<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCache;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextState;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonService;
use App\MediaProcessing\Subtitles\Timing\SpeechAligner;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use Closure;

/**
 * Checks subtitles against the speech of their videos: asks for a check, gives back what the
 * kept checks found, and runs the checks that wait once their video's speech profile is kept.
 *
 * An ask reads nothing. It keeps the subtitle as waiting and asks {@see SpeechProfiles} for the
 * video's profile, and Read Audio for Subtitle Checks reads the profile and then runs the check, so a
 * check never reads a video on a page load, a preview, or a scan. A check only finds a change,
 * and nothing is written until a person syncs, a task runs, or the setting for Bazarr allows it.
 *
 * Check New Subtitles Against the Audio decides when New Subtitles asks by itself, which
 * {@see askForNewSubtitle()} follows: For Every New Subtitle asks for every subtitle New Subtitles
 * lists, whatever brought it and whatever its timing check found, because a timing check only
 * compares the subtitle with a track inside the video, and most videos hold none it can use. A
 * check whose video's speech profile is kept runs from that profile and reads nothing again.
 */
class SpeechChecks
{
    /** The most waiting checks one run takes. */
    public const int RUN_BATCH = 200;

    public function __construct(
        private readonly SpeechCheckStore $store,
        private readonly SpeechProfiles $profiles,
        private readonly CueListLoader $cueLoader,
        private readonly EmbeddedTextCache $extractions,
        private readonly SpeechAligner $aligner,
        private readonly LanguageUtils $languages,
        private readonly Config $config,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Whether New Subtitles is on. While it is off nothing asks for a check by itself, whatever
     * Check New Subtitles Against the Audio and Check Subtitles from Bazarr Against the Audio
     * say, and only a person's ask reads a video.
     */
    public function asksByItself(): bool
    {
        return $this->config->settingBool(SubtitleChecks::ENABLED_SETTING);
    }

    /**
     * Takes away the waiting checks that a setting asked for, with the speech profile asks that
     * only they made, for Read Audio for Subtitle Checks while New Subtitles is off.
     *
     * @return Result<int> How many checks it took away.
     */
    public function dropSettingAsks(): Result
    {
        return $this->store->dropSettingAsks()->log($this->resultHandler, __METHOD__);
    }

    /** Check New Subtitles Against the Audio. */
    public function setting(): SpeechCheckSetting
    {
        return SpeechCheckSetting::fromSetting($this->config->settingString(SpeechCheckSetting::KEY));
    }

    /**
     * Asks for a check of this subtitle because a person asked, from the audio track they chose
     * or the one the language chooses, trying the speeds they chose or the aligner's. A check
     * asked before is run again.
     *
     * @param list<SubtitleSpeed>|null $speeds
     * @return Result<bool> Whether the check waits now.
     */
    public function ask(SpeechCheckSubject $subject, ?int $audioStream = null, ?array $speeds = null): Result
    {
        $asked = $this->store->ask($subject, $audioStream, true, speeds: $speeds)->log($this->resultHandler, __METHOD__);
        if ($asked->isFailure()) {
            return $asked;
        }
        $profile = $this->profiles->ask($subject->videoId, $subject->languageCode === '' ? null : $subject->languageCode, $audioStream)->log($this->resultHandler, __METHOD__);

        return $profile->isFailure() ? $profile : Result::successWithBool(true, 'Asked for a check of a subtitle against the audio.', LogLevel::Debug);
    }

    /**
     * The check a person who opened Sync to Audio sees: the kept one when it was asked from this
     * audio track and these speeds, or a new ask of them, which waits. A check that waits on a
     * setting's ask becomes the person's, so turning New Subtitles off never drops a read that a
     * person waits for.
     *
     * @param int|null $audioStream The audio track the person chose, or null when the language chooses it.
     * @param list<SubtitleSpeed>|null $speeds The speeds the person chose, or null when the aligner chooses them.
     */
    public function forPerson(SpeechCheckSubject $subject, ?int $audioStream, ?array $speeds = null): SpeechCheck
    {
        $kept = $this->known([$subject])[$subject->key()] ?? null;
        if ($kept !== null && self::answers($kept, $audioStream, $speeds)) {
            if ($kept->check->kind() === SpeechCheckKind::Waiting && !$kept->askedByPerson) {
                $this->store->claimForPerson($kept->key)->log($this->resultHandler, __METHOD__);
            }

            return $kept->check;
        }
        $this->ask($subject, $audioStream, $speeds)->log($this->resultHandler, __METHOD__);

        return SpeechCheck::waiting();
    }

    /**
     * Whether a kept check answers an ask from this audio track and these speeds. A check that
     * waits answers by what it was asked, and one that ran by what it tried. No speeds named
     * means the speeds Tabularr tries by default, so a check that tried only No Change does not
     * answer a person who went back to them.
     *
     * @param list<SubtitleSpeed>|null $speeds
     */
    private static function answers(SpeechCheckRow $kept, ?int $audioStream, ?array $speeds): bool
    {
        if ($audioStream !== null && $kept->audioStream !== $audioStream) {
            return false;
        }
        $wanted = array_map(static fn(SubtitleSpeed $speed): string => $speed->value, $speeds === null ? SpeechAligner::speedsFor() : SpeechAligner::chosen($speeds));
        $tried = $kept->check->kind() === SpeechCheckKind::Waiting
            ? array_map(static fn(SubtitleSpeed $speed): string => $speed->value, $kept->speeds === null ? SpeechAligner::speedsFor() : SpeechAligner::chosen($kept->speeds))
            : $kept->check->speedsTried;
        sort($wanted);
        sort($tried);

        return $wanted === $tried;
    }

    /**
     * Asks for a check of a new subtitle when Check New Subtitles Against the Audio is For Every
     * New Subtitle, whatever its timing check found. A subtitle checked or waiting already is left
     * as it is.
     *
     * @return Result<bool> Whether it asked.
     */
    public function askForNewSubtitle(SpeechCheckSubject $subject): Result
    {
        if (!$this->asksByItself() || $this->setting() !== SpeechCheckSetting::EveryNewSubtitle) {
            return Result::successWithBool(false, '', LogLevel::Debug);
        }

        return $this->askUnlessKept($subject);
    }

    /**
     * Asks for a check of this subtitle unless one is kept or waits, as the Bazarr trigger and a
     * timing check that wants a track inside the video checked do. It asks nothing while New Subtitles is
     * off, because no person asked.
     *
     * @return Result<bool> Whether it asked.
     */
    public function askUnlessKept(SpeechCheckSubject $subject): Result
    {
        if (!$this->asksByItself()) {
            return Result::successWithBool(false, '', LogLevel::Debug);
        }
        $asked = $this->store->ask($subject, null, false, onlyNew: true)->log($this->resultHandler, __METHOD__);
        if ($asked->isFailure() || $asked->getValue() === false) {
            return $asked;
        }
        $profile = $this->profiles->ask($subject->videoId, $subject->languageCode === '' ? null : $subject->languageCode)->log($this->resultHandler, __METHOD__);

        return $profile->isFailure() ? $profile : Result::successWithBool(true, '', LogLevel::Debug);
    }

    /**
     * The kept checks of these subtitles, the waiting ones too, by {@see SpeechCheckSubject::key()}.
     * A read that fails answers none, so the rows say no check rather than fail.
     *
     * @param list<SpeechCheckSubject> $subjects
     * @return array<string, SpeechCheckRow>
     */
    public function known(array $subjects): array
    {
        $found = $this->find($subjects)->log($this->resultHandler, __METHOD__);

        return $found->isSuccess() ? $found->getValue() : [];
    }

    /**
     * The kept checks {@see known()} answers, as a Result, for a caller that keeps what it makes of
     * them and must tell no check from a read that failed.
     *
     * @param list<SpeechCheckSubject> $subjects
     * @return Result<array<string, SpeechCheckRow>>
     */
    public function find(array $subjects): Result
    {
        return $this->store->find(array_values(array_unique(array_map(static fn(SpeechCheckSubject $subject): string => $subject->key(), $subjects))));
    }

    /**
     * Whether a check waits, as one text that changes whenever one is asked for or ends, or empty.
     *
     * @return Result<string>
     */
    public function owedState(): Result
    {
        return $this->store->owedState();
    }

    /**
     * Whether a check that a person asked for waits, which no wait of Tabularr's own may hold.
     *
     * @return Result<bool>
     */
    public function personWaits(): Result
    {
        return $this->store->personWaits();
    }

    /**
     * Runs the checks that wait and whose video's profile is kept now, and settles those whose
     * profile could not be read with the reason. A check whose profile is not read yet keeps
     * waiting, and so does one whose track waits to be extracted, which the answer counts.
     *
     * @param Closure(): bool $shouldStop Asked before each check; a yes ends the run.
     * @return Result<SpeechChecksRun> The checks it settled, and how many wait for an extraction.
     */
    public function runOwed(Closure $shouldStop): Result
    {
        $owed = $this->store->owed(self::RUN_BATCH)->log($this->resultHandler, __METHOD__);
        if ($owed->isFailure()) {
            return $owed;
        }
        $settled = [];
        $extracting = 0;
        foreach ($owed->getValue() as $row) {
            if ($shouldStop()) {
                break;
            }
            $check = $this->settle($row);
            if ($check === false) {
                $extracting++;
                continue;
            }
            if ($check === null) {
                continue;
            }
            $saved = $this->store->save($row, $check)->log($this->resultHandler, __METHOD__);
            if ($saved->isFailure()) {
                return $saved;
            }
            $settled[] = new SpeechCheckRow($row->key, $row->subject, $row->audioStream, $row->askedByPerson, $row->askedAt, $check, $row->videoPath);
        }

        return Result::successWithObject(new SpeechChecksRun($settled, $extracting), 'Ran ' . CountFormatter::withNoun(count($settled), 'check', 'checks') . ' against the audio.', LogLevel::Debug);
    }

    /**
     * Checks cues against the kept profile of their video now, for a task a person started. A
     * profile that is not kept, or was read from another track than the one asked for, is null.
     *
     * @param list<SubtitleSpeed>|null $speeds The speeds to try, or null when the aligner chooses them.
     * @return Result<SpeechCheck|null>
     */
    public function checkCues(int $videoId, CueList $cues, ?int $audioStream, ?array $speeds = null): Result
    {
        $profile = $this->profiles->profile($videoId)->log($this->resultHandler, __METHOD__);
        if ($profile->isFailure()) {
            return $profile;
        }
        $kept = $profile->getValue();
        if ($kept === null || ($audioStream !== null && $kept->track->index !== $audioStream)) {
            return Result::successWithNullableObject(null, SpeechCheck::class, '', LogLevel::Debug);
        }

        return Result::successWithObject($this->align($kept, $cues, $speeds), '', LogLevel::Debug);
    }

    /**
     * Drops each check asked for longer ago than Audio Reading Retention keeps a profile, and every
     * check of a video that is gone, for Prune History and Logs. A dropped check is asked for again
     * when a subtitle needs it.
     *
     * @return Result<int> how many checks were dropped
     */
    public function prune(int $now): Result
    {
        return $this->store->prune(DbClock::fromTimestamp($now - $this->config->settingInt('speech_profiles.keep_days') * 86_400));
    }

    /**
     * What a waiting check found, null while it still waits for its profile, or false while its
     * track waits for its video's tracks to be extracted. A subtitle whose cues cannot be read has
     * nothing to check, so its check is taken away. A video that changed on its drive since the
     * last scan is settled with that reason, because the next scan gives the subtitle a new check,
     * and a check whose profile is neither kept nor asked for asks for it again, so no check waits
     * for a read that never comes. A check of a subtitle file whose size or modified time changed
     * since it was asked is about a version of the file that is gone, and the page asks under the
     * new ones, so it is taken away before any profile is asked for or any line is lined up.
     */
    private function settle(SpeechCheckRow $row): SpeechCheck|false|null
    {
        if ($this->fileChanged($row->subject)) {
            $this->store->forget($row)->log($this->resultHandler, __METHOD__);

            return null;
        }
        $videoId = $row->subject->videoId;
        $profile = $this->profiles->profile($videoId)->log($this->resultHandler, __METHOD__);
        $kept = $profile->isSuccess() ? $profile->getValue() : null;
        if ($kept === null || ($row->audioStream !== null && $kept->track->index !== $row->audioStream)) {
            $refusal = $this->profiles->refusal($videoId)->log($this->resultHandler, __METHOD__);
            $refused = $refusal->isSuccess() ? $refusal->getValue() : null;
            if ($refused !== null) {
                return SpeechCheck::profileRefused($refused, DbClock::now());
            }
            $waits = $this->profiles->waits($videoId)->log($this->resultHandler, __METHOD__);
            if ($waits->isSuccess() && $waits->getValue() === false && ($row->askedByPerson || $this->asksByItself())) {
                $language = $row->subject->languageCode;
                $this->profiles->ask($videoId, $language === '' ? null : $language, $row->audioStream)->log($this->resultHandler, __METHOD__);
            }

            return null;
        }
        $cues = $this->cuesOf($row);
        if ($cues === false) {
            return false;
        }
        if ($cues === null) {
            $this->store->forget($row)->log($this->resultHandler, __METHOD__);

            return null;
        }

        return $this->align($kept, $cues, $row->speeds);
    }

    /**
     * Whether the subtitle file a check is about changed since it was asked, by its size and
     * modified time, which is one look at the file and no read of it. A track has no file of its
     * own, and its video's changes reach it through the video's profile.
     */
    private function fileChanged(SpeechCheckSubject $subject): bool
    {
        return $subject->filePath !== null && $subject->fileStamp !== ''
            && SubtitleComparisonService::fileStamp($subject->filePath) !== $subject->fileStamp;
    }

    /**
     * The check of cues against a profile, the same for the verdict New Subtitles shows and for a
     * task a person started, whose change Sync to Audio writes. It lines up only the cues that
     * overlap no other cue and leaves a change as no change only within
     * {@see SpeechAligner::VERDICT_UNCHANGED_MS}, so a subtitle half a second early or late is never
     * shown in sync, and a sync moves every subtitle the check shows early or late.
     *
     * @param list<SubtitleSpeed>|null $speeds
     */
    private function align(SpeechProfile $profile, CueList $cues, ?array $speeds = null): SpeechCheck
    {
        $alignment = $this->aligner->align($profile->forAligner(), $cues, $speeds, speechLinesOnly: true, unchangedMs: SpeechAligner::VERDICT_UNCHANGED_MS);
        $last = 0;
        foreach ($cues->cues as $cue) {
            $last = max($last, $cue->startMs);
        }
        $language = $profile->track->language;

        return SpeechCheck::ofAlignment($alignment, $profile, $language === null || $language === '' ? '' : $this->languages->displayName($language), $last, DbClock::now());
    }

    /**
     * The cues of the subtitle a check is about: a file read from its path, or a track from its
     * video's extracted text, which starts an extraction in the background when none is kept.
     * False while the extraction runs, and null when there are no cues to read. A video whose tracks
     * no extraction could read is read again only for a person who asked.
     */
    private function cuesOf(SpeechCheckRow $row): CueList|false|null
    {
        $subject = $row->subject;
        if ($subject->filePath !== null) {
            $cues = $this->cueLoader->fromPath($subject->filePath);
            if ($cues->isFailure()) {
                $this->logger->verbose('Could not read the cues of ' . LogText::path($subject->filePath) . ' to check them against the audio: ' . $cues->getMessage(), LogCategory::forClass(self::class));

                return null;
            }

            return $cues->getValue();
        }
        if ($row->videoPath === null) {
            return null;
        }
        $videoPath = $row->videoPath;
        $lookup = $this->extractions->inBackground(fn() => $this->extractions->lookup($subject->videoId, $videoPath, retriesLasting: $row->askedByPerson));
        if ($lookup->state === EmbeddedTextState::Pending) {
            return false;
        }
        $track = $lookup->manifest?->findTrack($subject->uniqueId, $subject->streamOrder);
        if ($lookup->manifest === null || $track === null) {
            return null;
        }
        $cues = $this->cueLoader->fromPath($this->extractions->trackPath($lookup->manifest, $track));

        return $cues->isSuccess() ? $cues->getValue() : null;
    }
}
