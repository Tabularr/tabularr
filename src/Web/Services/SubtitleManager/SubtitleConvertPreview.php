<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\Web\Services\Subtitles\SubtitlePreviewState;

/**
 * One subtitle's Convert preview in step 2: what its task writes, or why there is nothing.
 *
 * `converted` is the converter's result. For an embedded track whose task cleans too,
 * `cleaned` is the cleaner's run on the converted text, and `afterText` is what the Apply
 * writes either way. `sourceText` and `target` feed the video's Before and After.
 *
 * @phpstan-type Converted array{before: CueList, after: CueList, afterText: string, changes: list<array{index: int, kind: string, reason: string}>, keeps: list<string>, drops: list<string>}
 * @phpstan-type Cleaned array{before: CueList, after: CueList, afterText: string, wouldWrite: bool, skipped: string, changes: list<array{identity: string, originalIndex: int, kind: string, score: int, reason: string, corrected: string}>, reasons: list<string>}
 */
final readonly class SubtitleConvertPreview
{
    /**
     * @param Converted|null $converted
     * @param Cleaned|null $cleaned
     */
    private function __construct(
        public SubtitlePreviewState $state,
        public string $reason,
        public ?SourceFingerprint $fingerprint,
        public string $source,
        public string $target,
        public string $sourceText,
        public ?array $converted,
        public ?array $cleaned,
    ) {}

    /**
     * @param Converted $converted
     * @param Cleaned|null $cleaned
     */
    public static function ready(
        string $source,
        string $target,
        string $sourceText,
        array $converted,
        ?array $cleaned,
        ?SourceFingerprint $fingerprint,
    ): self {
        return new self(SubtitlePreviewState::Ready, '', $fingerprint, $source, $target, $sourceText, $converted, $cleaned);
    }

    public static function pending(): self
    {
        return new self(SubtitlePreviewState::Pending, '', null, '', '', '', null, null);
    }

    public static function failed(string $reason, ?SourceFingerprint $fingerprint = null): self
    {
        return new self(SubtitlePreviewState::Failed, $reason, $fingerprint, '', '', '', null, null);
    }

    /** The text the Apply writes. */
    public function afterText(): string
    {
        return $this->cleaned !== null && $this->cleaned['wouldWrite'] ? $this->cleaned['afterText'] : ($this->converted['afterText'] ?? '');
    }
}
