<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\Web\Services\Subtitles\SubtitlePreviewState;

/**
 * One subtitle's preview in step 2: the engine's result, or why there is none yet.
 *
 * `fingerprint` is the source as the preview read it, which the Apply sends back so a file
 * changed after its preview is refused. `name` is the name the engine was given, which
 * decides the language gate.
 *
 * @phpstan-type CleanResult array{before: CueList, after: CueList, afterText: string, wouldWrite: bool, skipped: string, changes: list<array{identity: string, originalIndex: int, kind: string, score: int, reason: string, corrected: string}>, reasons: list<string>}
 */
final readonly class SubtitleStepPreview
{
    /** @param CleanResult|null $clean */
    private function __construct(
        public SubtitlePreviewState $state,
        public string $reason,
        public ?SourceFingerprint $fingerprint,
        public string $name,
        public ?array $clean,
    ) {}

    /** @param CleanResult $clean */
    public static function ready(array $clean, ?SourceFingerprint $fingerprint, string $name): self
    {
        return new self(SubtitlePreviewState::Ready, '', $fingerprint, $name, $clean);
    }

    public static function pending(): self
    {
        return new self(SubtitlePreviewState::Pending, '', null, '', null);
    }

    public static function failed(string $reason, ?SourceFingerprint $fingerprint = null): self
    {
        return new self(SubtitlePreviewState::Failed, $reason, $fingerprint, '', null);
    }
}
