<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Naming\SubtitleNameConflict;

/**
 * One external subtitle file a plan names: the video it belongs to, its path, the
 * fingerprint the user approved, the Keep and Remove choices of a Clean, and the new name
 * and taken-name choice of a Name and language rename.
 */
final readonly class SubtitleFileEntry implements PlanEntryInterface
{
    /** @param array<string, 'keep'|'remove'> $lineOverrides keyed by `CleanCueIdentity` */
    public function __construct(
        public int                  $videoId,
        public string               $path,
        public int                  $fingerprintSize,
        public int                  $fingerprintMtime,
        public array                $lineOverrides,
        public string               $newName = '',
        public SubtitleNameConflict $onConflict = SubtitleNameConflict::Skip,
    ) {}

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
