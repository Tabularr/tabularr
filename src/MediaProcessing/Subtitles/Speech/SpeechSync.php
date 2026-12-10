<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use Closure;

/**
 * Finds the change that lines a subtitle up with the speech of its video, for a task a person
 * started with the method Against the Speech.
 *
 * A kept profile is used when there is one. Otherwise the task reads the profile itself, because
 * a person started it, which reads the whole video file once, and keeps it for the next sync.
 */
class SpeechSync
{
    public function __construct(
        private readonly SpeechChecks $checks,
        private readonly SpeechProfiles $profiles,
        private readonly SpeechProfileAsks $asks,
        private readonly SpeechProfileFileRead $fileRead,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * What a check of these cues against the speech of this video finds, which holds the change
     * to write or the reason there is none. A read the task stopped is a no-op.
     *
     * @param string|null $subtitleLanguage The subtitle's language, which chooses the audio track when the film's original language is not known.
     * @param int|null $audioStream The audio track a person chose, by its place among the video's audio tracks.
     * @param Closure(): bool $shouldStop Asked while FFmpeg reads; a yes ends the read.
     * @param list<SubtitleSpeed>|null $speeds The speeds to try, as a person chose them, or null for the aligner's own.
     * @return Result<SpeechCheck>
     */
    public function check(int $videoId, CueList $cues, ?string $subtitleLanguage, ?int $audioStream, Closure $shouldStop, ?array $speeds = null): Result
    {
        $kept = $this->checks->checkCues($videoId, $cues, $audioStream, $speeds)->log($this->resultHandler, __METHOD__);
        if ($kept->isFailure()) {
            return $kept;
        }
        if ($kept->getValue() !== null) {
            return Result::successWithObject($kept->getValue(), '', LogLevel::Debug);
        }
        $asked = $this->profiles->ask($videoId, $subtitleLanguage, $audioStream)->log($this->resultHandler, __METHOD__);
        if ($asked->isFailure()) {
            return $asked;
        }
        $ask = $this->asks->of($videoId)->log($this->resultHandler, __METHOD__);
        if ($ask->isFailure()) {
            return $ask;
        }
        if ($ask->getValue() === null) {
            return Result::successWithObject(SpeechCheck::profileRefused(SpeechProfileRefusal::ReadFailed, DbClock::now()), '', LogLevel::Debug);
        }
        $read = $this->fileRead->read($ask->getValue(), $shouldStop)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return $read;
        }
        $done = $read->getValue();
        if ($done->outcome === SpeechProfileRead::STOPPED) {
            return Result::noOp('The read of the speech was stopped.', LogLevel::Info);
        }
        if ($done->outcome !== SpeechProfileRead::READ) {
            return Result::successWithObject(SpeechCheck::profileRefused($done->refusal ?? SpeechProfileRefusal::ReadFailed, DbClock::now()), '', LogLevel::Debug);
        }
        $checked = $this->checks->checkCues($videoId, $cues, $audioStream, $speeds)->log($this->resultHandler, __METHOD__);
        if ($checked->isFailure()) {
            return $checked;
        }

        return Result::successWithObject($checked->getValue() ?? SpeechCheck::profileRefused(SpeechProfileRefusal::ReadFailed, DbClock::now()), '', LogLevel::Debug);
    }
}
