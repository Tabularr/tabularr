<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleApply;

use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Naming\SubtitleNameChange;

/**
 * One subtitle a step 2 Apply names: its source key, the fingerprint its preview showed
 * when there was one, its Keep and Remove choices, and its Name and language change.
 *
 * The key is {@see \App\MediaProcessing\Subtitles\Inventory\SubtitleSource::key()}, and the
 * router trusts nothing in it until the inventory lists a source with the same key.
 */
final readonly class SubtitleApplySelection
{
    /** @param array<string, 'keep'|'remove'> $lineOverrides */
    public function __construct(
        public string              $key,
        public int                 $videoId,
        public ?int                $fingerprintSize,
        public ?int                $fingerprintMtime,
        public array               $lineOverrides,
        public ?SubtitleNameChange $nameChange = null,
    ) {}

    /** The fingerprint the preview showed, or null when the source was never previewed. */
    public function fingerprint(): ?SourceFingerprint
    {
        return $this->fingerprintSize === null || $this->fingerprintMtime === null
            ? null
            : new SourceFingerprint($this->fingerprintSize, $this->fingerprintMtime);
    }
}
