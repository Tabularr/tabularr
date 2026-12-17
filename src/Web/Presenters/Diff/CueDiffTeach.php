<?php

declare(strict_types=1);

namespace App\Web\Presenters\Diff;

use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;

/**
 * A row's way to teach the cleaner from one cue: the list of the person's own strings the cue's
 * text goes to, Strings to Keep for a cue the cleaner removed and Strings to Remove for a cue the
 * person removed, and that text as the cleaner matches it.
 */
final readonly class CueDiffTeach
{
    /** @param SubtitleCleaningOptions::STRINGS_TO_KEEP|SubtitleCleaningOptions::STRINGS_TO_REMOVE $list */
    public function __construct(
        public string $list,
        public string $text,
    ) {}

    public function keeps(): bool
    {
        return $this->list === SubtitleCleaningOptions::STRINGS_TO_KEEP;
    }

    /** The button's label. */
    public function label(): string
    {
        return $this->keeps() ? 'Always Keep' : 'Always Remove';
    }

    /** What the button adds and where the list is, which its tooltip says. */
    public function tooltip(): string
    {
        return $this->keeps()
            ? 'Adds “' . $this->text . '” to Strings to Keep in Clean Options, so a cue that holds it is never removed.'
            : 'Adds “' . $this->text . '” to Strings to Remove in Clean Options, so a cue that holds it is always removed.';
    }
}
