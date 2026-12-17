<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\MediaProcessing\Subtitles\Cues\CueHolds;
use App\MediaProcessing\Subtitles\Cues\EditedCue;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Naming\SubtitleNameConflict;

/**
 * One external subtitle file a plan names: the video it belongs to, its path, the
 * fingerprint the user approved, the Keep and Remove choices of a Clean, the cues a person
 * edited in Clean or Fix, the changes of a Fix a person left out, the whole cue list of an
 * Edit, and the new name and
 * taken-name choice of a Name and language rename.
 */
final readonly class SubtitleFileEntry implements PlanEntryInterface
{
    /**
     * @param array<string, 'keep'|'remove'> $lineOverrides keyed by `CleanCueIdentity`
     * @param array<string, string> $cueEdits the text a person wrote for each cue, keyed by `CleanCueIdentity`
     * @param list<list<string>> $undoneChanges the changes of a fix a person left out, by the identities of their cues
     * @param list<EditedCue> $editedCues the whole cue list a person left in the Edit step
     */
    public function __construct(
        public int                  $videoId,
        public string               $path,
        public int                  $fingerprintSize,
        public int                  $fingerprintMtime,
        public array                $lineOverrides,
        public string               $newName = '',
        public SubtitleNameConflict $onConflict = SubtitleNameConflict::Skip,
        public array                $cueEdits = [],
        public array                $undoneChanges = [],
        public array                $editedCues = [],
    ) {}

    /** The cues the person settled by hand, which a run leaves as the person left them. */
    public function holds(): CueHolds
    {
        return new CueHolds($this->cueEdits, $this->undoneChanges);
    }

    #[\Override]
    public function targetPath(): string
    {
        return $this->path;
    }

    /** The size and modification time the user approved. */
    public function fingerprint(): SourceFingerprint
    {
        return new SourceFingerprint($this->fingerprintSize, $this->fingerprintMtime);
    }
}
