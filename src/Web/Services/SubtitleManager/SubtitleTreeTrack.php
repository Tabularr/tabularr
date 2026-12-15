<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

/**
 * One subtitle's row in the Edit Subtitles tree, as the view renders it.
 *
 * `key` is the source's identity, {@see \App\MediaProcessing\Subtitles\Inventory\SubtitleSource::key()}.
 * `id` is a short stand-in for it, unique within the tree, which links the row to its chip.
 * `name` is an external file's name after the video's stem, such as `.en.srt`, or the whole
 * name when it does not follow the video, or an embedded track's title. `languageCode` is
 * empty for a subtitle with no language, which the view shows as `??`. `refusals` maps each
 * {@see SubtitleAction} value to why it cannot process this subtitle, or to an empty string.
 * `conversions` maps each action that converts the video to MKV to the video's format.
 */
final readonly class SubtitleTreeTrack
{
    /**
     * @param list<array{kind: string, label: string, title: string}> $statuses
     * @param array<string, string> $refusals
     * @param array<string, string> $conversions
     */
    public function __construct(
        public string $key,
        public string $id,
        public bool $external,
        public string $name,
        public ?int $trackNumber,
        public string $fileName,
        public string $languageCode,
        public string $languageName,
        public bool $default,
        public bool $forced,
        public bool $hearingImpaired,
        public bool $commentary,
        public string $formatLabel,
        public ?int $cueCount,
        public bool $imageBased,
        public bool $readsAsWarning,
        public array $statuses,
        public array $refusals,
        public bool $hearingImpairedFlag = false,
        public ?int $subtitleFileId = null,
        public array $conversions = [],
    ) {}

    /** Where the SDH mark comes from, for the Flags column's tooltip. */
    public function hearingImpairedSource(): string
    {
        return match (true) {
            $this->external => 'Hearing Impaired (SDH), read from the file name',
            $this->hearingImpairedFlag => 'Hearing Impaired (SDH), set by the track\'s flag',
            default => 'Hearing Impaired (SDH), read from the track title',
        };
    }

    /** The track's name for a tooltip or a reason, such as `.en.srt` or `Track 3, English SDH`. */
    public function label(): string
    {
        if ($this->external) {
            return $this->name;
        }
        $number = $this->trackNumber === null ? 'Track' : 'Track ' . $this->trackNumber;

        return $this->name === '' ? $number : $number . ', ' . $this->name;
    }

    /** A chip's tooltip, such as `English, .en.srt` or `Chinese, Track 7, Simplified`. */
    public function chipTitle(): string
    {
        $parts = [$this->languageName !== '' ? $this->languageName : 'No language'];
        if ($this->external) {
            $parts[] = $this->name;
        } else {
            $parts[] = $this->trackNumber === null ? 'Track' : 'Track ' . $this->trackNumber;
            if ($this->name !== '') {
                $parts[] = $this->name;
            }
        }

        return implode(', ', $parts);
    }
}
