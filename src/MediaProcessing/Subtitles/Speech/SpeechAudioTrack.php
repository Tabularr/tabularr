<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;

/**
 * One audio track of a video as a speech profile read sees it: its place among the file's audio
 * tracks, which FFmpeg reads as `0:a:<index>`, its codec and channel layout, its language as a
 * two-letter code, its name, and the roles its container flags.
 */
final readonly class SpeechAudioTrack
{
    /**
     * FFmpeg's named channel layouts that hold a center channel. A mono track is left out,
     * because its one channel is the whole track, which the downmix reads as it is.
     *
     * @var list<string>
     */
    private const array CENTER_LAYOUTS = [
        '3.0', '4.0', '3.1', '5.0', '5.0(side)', '4.1', '5.1', '5.1(side)', '6.0', '3.1.2', 'hexagonal', '6.1',
        '6.1(back)', '7.0', '7.0(front)', '7.1', '7.1(wide)', '7.1(wide-side)', '5.1.2', 'octagonal', '5.1.4',
        '7.1.2', '7.1.4', '7.2.3', '9.1.4', '9.1.6', 'hexadecagonal', '22.2',
    ];

    /**
     * @param int $index Its place among the file's audio tracks, from 0.
     * @param string|null $language Its language as an upper-case two-letter code, or null when the track names none.
     * @param float|null $durationSeconds How long the track plays, or null when the container does not say.
     */
    public function __construct(
        public int $index,
        public string $codec,
        public int $channels,
        public string $layout,
        public ?string $language,
        public string $title,
        public bool $isDefault = false,
        public bool $isOriginal = false,
        public bool $isCommentary = false,
        public bool $isDescription = false,
        public ?float $durationSeconds = null,
    ) {}

    /**
     * The track one stream of `ffprobe -show_streams -select_streams a` describes, at this place
     * among the audio tracks.
     *
     * @param array<string, mixed> $stream
     */
    public static function fromFfprobeStream(array $stream, int $index, LanguageUtils $languages): self
    {
        $tags = is_array($stream['tags'] ?? null) ? $stream['tags'] : [];
        $disposition = is_array($stream['disposition'] ?? null) ? $stream['disposition'] : [];
        $flag = static fn(string $name): bool => Cast::toInt($disposition[$name] ?? 0) === 1;
        $tag = static function (string $name) use ($tags): string {
            foreach ($tags as $key => $value) {
                if (strtolower((string) $key) === $name) {
                    return trim(Cast::toString($value));
                }
            }

            return '';
        };
        $handler = $tag('handler_name');
        $title = $tag('title');

        return new self(
            $index,
            strtolower(Cast::toString($stream['codec_name'] ?? '')),
            max(0, Cast::toInt($stream['channels'] ?? 0)),
            strtolower(Cast::toString($stream['channel_layout'] ?? '')),
            $languages->normalizeToIso2($tag('language')),
            // An MP4 often names every track SoundHandler, which says nothing about it.
            $title !== '' ? $title : (preg_match('/^(sound|audio)\s*handler$/i', $handler) === 1 ? '' : $handler),
            $flag('default'),
            $flag('original'),
            $flag('comment'),
            $flag('visual_impaired') || $flag('descriptions'),
            self::durationOf($stream, $tags),
        );
    }

    /**
     * How long a stream plays, from its own duration, which an MP4 gives, or else from the
     * DURATION tag, such as "01:23:45.678000000", which MKVToolNix writes in a Matroska file.
     * Null when neither says, or says nothing above zero.
     *
     * @param array<string, mixed> $stream
     * @param array<array-key, mixed> $tags
     */
    private static function durationOf(array $stream, array $tags): ?float
    {
        $seconds = is_numeric($stream['duration'] ?? null) ? (float) $stream['duration'] : 0.0;
        if ($seconds > 0) {
            return $seconds;
        }
        foreach ($tags as $key => $value) {
            if (str_starts_with(strtolower((string) $key), 'duration')
                && preg_match('/^(\d+):(\d{2}):(\d{2}(?:\.\d+)?)$/', trim(Cast::toString($value)), $parts) === 1) {
                $seconds = (int) $parts[1] * 3600 + (int) $parts[2] * 60 + (float) $parts[3];

                return $seconds > 0 ? $seconds : null;
            }
        }

        return null;
    }

    /**
     * Whether the track is a commentary or a description for people who cannot see the picture,
     * by its container's flag or by its name, because neither is the film's own speech.
     */
    public function isNarration(): bool
    {
        if ($this->isCommentary || $this->isDescription) {
            return true;
        }
        if (preg_match('/\bAD\b/', $this->title) === 1) {
            return true;
        }
        $name = mb_strtolower($this->title);
        foreach (SettingsRegistry::SPEECH_NARRATION_TRACK_WORDS as $word) {
            if (str_contains($name, $word)) {
                return true;
            }
        }

        return false;
    }

    /** The channel a profile reads: the center where the layout names one, else the downmix. */
    public function channel(): SpeechChannel
    {
        if ($this->channels < 3) {
            return SpeechChannel::Downmix;
        }
        if (str_contains($this->layout, '+')) {
            return in_array('FC', explode('+', strtoupper($this->layout)), true) ? SpeechChannel::Center : SpeechChannel::Downmix;
        }

        return in_array($this->layout, self::CENTER_LAYOUTS, true) ? SpeechChannel::Center : SpeechChannel::Downmix;
    }
}
