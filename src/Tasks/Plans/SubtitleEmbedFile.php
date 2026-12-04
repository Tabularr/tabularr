<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;

/**
 * One subtitle file of a {@see SubtitleEmbedEntry}: its path and fingerprint, and the
 * language, forced and SDH marks its track takes. An empty language embeds as undetermined.
 */
final readonly class SubtitleEmbedFile
{
    public function __construct(
        public string $path,
        public int    $fingerprintSize,
        public int    $fingerprintMtime,
        public string $language,
        public bool   $forced,
        public bool   $hearingImpaired,
    ) {}

    /** The file's size and modification time when step 2 read it. */
    public function fingerprint(): SourceFingerprint
    {
        return new SourceFingerprint($this->fingerprintSize, $this->fingerprintMtime);
    }
}
