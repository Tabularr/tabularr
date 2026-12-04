<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Naming;

/**
 * The properties Label reads and writes on a subtitle: its language as a two-letter code,
 * empty when it has none, its forced and default role, its SDH, AD, commentary and original
 * flags, and an embedded track's title.
 *
 * `hearingImpaired` is SDH as the tree shows it, which a title such as "English SDH" also
 * sets. `hearingImpairedFlag` is the track's own flag, which is what Edit Tracks writes. An
 * external file's state is what its name says, and its title is always empty.
 */
final readonly class SubtitleTrackState
{
    public function __construct(
        public string $languageCode,
        public bool   $default,
        public bool   $forced,
        public bool   $hearingImpaired,
        public bool   $hearingImpairedFlag,
        public bool   $visualImpaired = false,
        public bool   $commentary = false,
        public bool   $original = false,
        public string $title = '',
    ) {}

    public function equals(self $other): bool
    {
        return $this->languageCode === $other->languageCode
            && $this->default === $other->default
            && $this->forced === $other->forced
            && $this->hearingImpaired === $other->hearingImpaired
            && $this->hearingImpairedFlag === $other->hearingImpairedFlag
            && $this->visualImpaired === $other->visualImpaired
            && $this->commentary === $other->commentary
            && $this->original === $other->original
            && $this->title === $other->title;
    }
}
