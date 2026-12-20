<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleApply;

use App\MediaProcessing\Subtitles\Cues\EditedCue;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Naming\SubtitleNameChange;

/**
 * One subtitle a step 2 Apply names: its source key, the fingerprint its preview showed
 * when there was one, its Keep and Remove choices, the cues a person edited, the changes of a
 * fix a person left out, the whole cue list of an Edit, and its Name and language change.
 *
 * The key is {@see \App\MediaProcessing\Subtitles\Inventory\SubtitleSource::key()}, and the
 * router trusts nothing in it until the inventory lists a source with the same key.
 */
final readonly class SubtitleApplySelection
{
    /**
     * @param array<string, 'keep'|'remove'> $lineOverrides
     * @param array<string, string> $cueEdits
     * @param list<list<string>> $undoneChanges
     * @param list<EditedCue>|null $editedCues null where the person edited no cue, and an empty list where the person deleted every cue
     */
    public function __construct(
        public string              $key,
        public int                 $videoId,
        public ?int                $fingerprintSize,
        public ?int                $fingerprintMtime,
        public array               $lineOverrides,
        public ?SubtitleNameChange $nameChange = null,
        public array               $cueEdits = [],
        public array               $undoneChanges = [],
        public ?array              $editedCues = null,
    ) {}

    /** Whether the person's edit leaves no cue that a save would write, because each one was deleted or has no text. */
    public function hasNoCueLeft(): bool
    {
        return $this->editedCues !== null
            && !array_any($this->editedCues, static fn(EditedCue $cue): bool => $cue->hasText());
    }

    /** The fingerprint the preview showed, or null when the source was never previewed. */
    public function fingerprint(): ?SourceFingerprint
    {
        return $this->fingerprintSize === null || $this->fingerprintMtime === null
            ? null
            : new SourceFingerprint($this->fingerprintSize, $this->fingerprintMtime);
    }
}
