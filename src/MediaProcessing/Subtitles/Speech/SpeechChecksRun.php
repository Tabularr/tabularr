<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

/**
 * What one pass over the checks against the audio did: the checks it settled, and how many it
 * left waiting because the track they are about waits for its video's tracks to be extracted,
 * which Read Audio for Subtitle Checks waits for before it ends.
 */
final readonly class SpeechChecksRun
{
    /** @param list<SpeechCheckRow> $settled */
    public function __construct(
        public array $settled,
        public int $extracting = 0,
    ) {}
}
