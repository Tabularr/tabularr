<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\RunStop;
use App\Core\Models\WorkStops;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckKind;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckWords;
use App\MediaProcessing\Subtitles\Speech\SpeechKeptLines;
use App\MediaProcessing\Subtitles\Speech\SpeechSync;
use App\MediaProcessing\Subtitles\Timing\SubtitleRetimer;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncChange;
use App\Tasks\Execution\TaskDeadline;

/**
 * The change that lines one SRT track of a video up with the audio of the video, for Retime
 * Embedded Subtitles with the Sync Method Against the Audio. A track it leaves as it was gets a
 * no-op whose message is the reason, which the video's report lists under the track.
 */
final readonly class SpeechSyncedTrack
{
    /** The reason of a track the audio found already in sync, which needed nothing. */
    public const string IN_SYNC = 'Already in sync with the audio';

    /** How the reason of a track the audio could not line up starts, followed by why. */
    public const string NOT_SYNCED = 'Not synced to the audio, because ';

    public function __construct(
        private SpeechSync $speechSync,
        private CueListLoader $cueLoader,
        private TaskDeadline $deadline,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * @param int|null $videoId The video's media file, or null when Tabularr holds no row for it.
     * @param string $language The track's language, which chooses the audio track when the film's original language is not known.
     * @param int|null $audioStream The audio track a person chose, by its place among the video's audio tracks.
     * @param list<SubtitleSpeed>|null $speeds The speeds to try, or null for the aligner's own.
     * @param bool $keepEveryLine Whether every line the check would take out is kept where it has a place.
     * @param array<string, 'keep'|'remove'> $choices The track's choices from Sync to Audio in Edit Subtitles: the lines a
     *        person kept with Keep, and the lines a person took out with Take Out while Keep Every Line is on.
     * @return array{SubtitleSyncChange, string|null}|Result<mixed> The change with what makes the match weak when the
     *         check is only fairly sure of it, as {@see SpeechCheckWords::weakMatch()} says it, or the result that
     *         leaves the track as it was, which fails with the Stop as its reason when a Stop ended the read of the audio.
     */
    public function change(?int $videoId, string $language, string $text, ?int $audioStream, ?array $speeds = null, bool $keepEveryLine = false, array $choices = []): array|Result
    {
        if ($videoId === null) {
            return Result::noOp(self::NOT_SYNCED . 'Tabularr holds no row for the video', LogLevel::Verbose);
        }
        $cues = $this->cueLoader->fromText($text, 'srt', 'track.srt')->log($this->resultHandler, __METHOD__);
        if ($cues->isFailure()) {
            return Result::noOp(SubtitleRetimer::NO_TIMING, LogLevel::Verbose);
        }
        $checked = $this->speechSync->check($videoId, $cues->getValue(), $language === '' ? null : $language, $audioStream, fn(): bool => $this->deadline->stopAsked(), $speeds)
            ->log($this->resultHandler, __METHOD__);
        if ($checked->isNoOp()) {
            return WorkStops::mark(Result::dependencyFailure('The read of the audio was stopped'), RunStop::Stop);
        }
        if ($checked->isFailure()) {
            return Result::dependencyFailure('Could not listen to the audio of the video')->withCause($checked);
        }
        $check = $checked->getValue();
        if ($check->kind() === SpeechCheckKind::InSync) {
            return Result::noOp(self::IN_SYNC, LogLevel::Verbose);
        }

        $change = $check->change();
        if ($change === null) {
            return Result::noOp(self::NOT_SYNCED . SpeechCheckWords::reason($check), LogLevel::Verbose);
        }
        $chosen = SpeechKeptLines::chosen($change, $cues->getValue()->cues, $keepEveryLine, $choices);

        return [$chosen, SpeechCheckWords::weakMatch($check)];
    }

    /** Why the audio could not line a track up, from the reason {@see change()} gave for leaving it. */
    public static function whyNotSynced(string $reason): string
    {
        return str_starts_with($reason, self::NOT_SYNCED) ? substr($reason, \strlen(self::NOT_SYNCED)) : $reason;
    }
}
