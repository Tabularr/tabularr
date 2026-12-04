<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\StreamKind;

/**
 * Tracks to Keep for one track type: which tracks stay, the extra removals, and what
 * happens when no track matches.
 *
 * The languages are lowercase ISO 639-1 codes or {@see TrackRecipeV2::ORIGINAL_LANGUAGE}.
 * Audio reads `removeCommentary`, and subtitles read `keepForced` and `removeSdh`. None
 * removes every subtitle and reads no other field.
 */
final readonly class KeepSetting
{
    /**
     * @param list<string> $languages
     */
    public function __construct(
        public KeepMode $mode = KeepMode::Leave,
        public array $languages = [],
        public bool $removeCommentary = false,
        public bool $removeSdh = false,
        public bool $keepForced = false,
        public bool $removeNoLanguage = false,
        public bool $onePerLanguage = false,
        public IfNoneMatch $ifNoneMatch = IfNoneMatch::KeepAll,
    ) {}

    public function isLeave(): bool
    {
        return $this->mode === KeepMode::Leave;
    }

    /**
     * Whether an empty list leaves nothing to keep by, so every track stays. An empty list of
     * subtitles with Keep Forced Tracks keeps the forced ones alone, and All Except These with
     * an empty list is how the other options run alone.
     */
    public function keepsEverything(): bool
    {
        return $this->mode === KeepMode::Only && $this->languages === [] && !$this->keepForced;
    }

    /**
     * The stored shape. Leave as Is and None store their mode alone, and the other modes
     * store every field the track type offers.
     *
     * @return array<string, mixed>
     */
    public function toArray(StreamKind $kind): array
    {
        if ($this->isLeave() || $this->mode === KeepMode::None) {
            return ['mode' => $this->mode->value];
        }
        $out = ['mode' => $this->mode->value, 'languages' => $this->languages];
        if ($kind === StreamKind::Audio) {
            $out['remove_commentary'] = $this->removeCommentary;
        }
        if ($kind === StreamKind::Text) {
            $out['keep_forced'] = $this->keepForced;
            $out['remove_sdh'] = $this->removeSdh;
        }
        $out['remove_no_language'] = $this->removeNoLanguage;
        $out['one_per_language'] = $this->onePerLanguage;
        $out['if_none_match'] = $this->ifNoneMatch->value;

        return $out;
    }
}
