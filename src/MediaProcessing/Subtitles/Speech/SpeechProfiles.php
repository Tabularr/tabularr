<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;

/**
 * The way any code asks for a video's speech profile and reads it once it is kept.
 *
 * An ask reads nothing itself, because a read takes the whole video file from its drive, from
 * about ten seconds to a few minutes for a film. It notes the file, and Read Audio for Subtitle Checks,
 * which the background runner starts while an ask waits and no library scan runs, reads it in
 * the background. {@see profile()} then gives the profile back for as long as the file is
 * unchanged and the profile is kept, which Audio Reading Retention decides.
 */
class SpeechProfiles
{
    public function __construct(
        private readonly SpeechProfileStore $store,
        private readonly SpeechProfileAsks $asks,
        private readonly LanguageUtils $languages,
        private readonly Config $config,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Asks for the speech profile of this media file, for a subtitle in this language, from the
     * audio track a person chose when one did. It answers false when a kept profile already
     * answers the ask, and true when the file waits for Read Audio for Subtitle Checks.
     *
     * @param string|null $subtitleLanguage The subtitle's language, as a code or a name, which chooses the track when the film's original language is not known.
     * @param int|null $audioStream The audio track a person chose, by its place among the file's audio tracks.
     * @return Result<bool>
     */
    public function ask(int $mediaFileId, ?string $subtitleLanguage = null, ?int $audioStream = null): Result
    {
        $kept = $this->store->keptStream($mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($kept->isFailure()) {
            return $kept;
        }
        $stream = $kept->getValue();
        if ($stream !== null && ($audioStream === null || $audioStream === $stream)) {
            return Result::successWithBool(false, 'The speech profile of media file ' . $mediaFileId . ' is kept already.', LogLevel::Debug);
        }
        $asked = $this->asks->ask($mediaFileId, $this->languages->normalizeToIso2($subtitleLanguage), $audioStream)->log($this->resultHandler, __METHOD__);

        return $asked->isFailure() ? $asked : Result::successWithBool(true, 'Asked for the speech profile of media file ' . $mediaFileId . '.', LogLevel::Debug);
    }

    /**
     * The kept speech profile of this media file while the file is unchanged, or null when none
     * is kept. A profile given back counts as used now, for Audio Reading Retention.
     *
     * @return Result<SpeechProfile|null>
     */
    public function profile(int $mediaFileId): Result
    {
        return $this->store->find($mediaFileId);
    }

    /**
     * Whether an ask for this media file's profile waits to be read.
     *
     * @return Result<bool>
     */
    public function waits(int $mediaFileId): Result
    {
        return $this->asks->waits($mediaFileId);
    }

    /**
     * Why the last ask for this media file's profile could not be read, such as a file with only
     * dubs, or null when it was read, still waits, or was never made.
     *
     * @return Result<SpeechProfileRefusal|null>
     */
    public function refusal(int $mediaFileId): Result
    {
        return $this->asks->refusalOf($mediaFileId);
    }

    /**
     * Drops the profiles that Audio Reading Retention no longer keeps, those not used for its
     * days and those of files gone or changed, and the asks refused that long ago or whose file is
     * gone. {@see AudioReadingSpace} holds what is left to Most Space for Audio Readings.
     *
     * @return Result<int> How many profiles and asks it dropped.
     */
    public function prune(int $now): Result
    {
        $profiles = $this->store->prune($now)->log($this->resultHandler, __METHOD__);
        if ($profiles->isFailure()) {
            return $profiles;
        }
        $asks = $this->asks->prune(DbClock::fromTimestamp($now - $this->config->settingInt('speech_profiles.keep_days') * 86_400))->log($this->resultHandler, __METHOD__);
        if ($asks->isFailure()) {
            return $asks;
        }
        $dropped = $profiles->getValue() + $asks->getValue();

        return Result::successWithInt($dropped, 'Dropped ' . CountFormatter::withNoun($dropped, 'old speech profile or ask', 'old speech profiles and asks') . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
