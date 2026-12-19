<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Analysis\Embedded;

use App\Core\Utils\Cast;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageDetection;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageEvidence;

/** Compact parsed content retained independently of the extracted-file cache. */
final readonly class EmbeddedSubtitleAnalysis
{
    /**
     * @param list<int> $ends
     * @param list<array{start:int,end:int,text:string}> $dialogue
     */
    public function __construct(
        public string $trackKey,
        public string $format,
        public string $signature,
        public array $ends,
        public array $dialogue,
        public bool $dialogueAvailable,
        public bool $readableText,
        public bool $blank,
        public ?LanguageDetection $language,
    ) {}

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return ['track_key' => $this->trackKey, 'format' => $this->format, 'signature' => $this->signature,
            'ends' => $this->ends, 'dialogue' => $this->dialogue, 'dialogue_available' => $this->dialogueAvailable,
            'readable_text' => $this->readableText, 'blank' => $this->blank,
            'language' => $this->language === null ? null : ['language' => $this->language->language,
                'confidence' => $this->language->confidence, 'runner_up' => $this->language->runnerUp,
                'runner_up_ratio' => $this->language->runnerUpRatio, 'evidence' => $this->language->evidence->value]];
    }

    /** @param array<string,mixed> $raw */
    public static function fromArray(array $raw): ?self
    {
        // An analysis without `blank` is a cache miss, and the track is read again. Every analysis
        // an earlier version saved has one, because R122EmbeddedSubtitleAnalysisSaysBlank gave it.
        if (!is_array($raw['ends'] ?? null) || !is_array($raw['dialogue'] ?? null) || !is_bool($raw['blank'] ?? null)) {
            return null;
        }
        $ends = [];
        foreach ($raw['ends'] as $end) {
            if (!is_int($end)) {
                return null;
            }
            $ends[] = $end;
        }
        $dialogue = [];
        foreach ($raw['dialogue'] as $cue) {
            if (!is_array($cue) || !is_int($cue['start'] ?? null) || !is_int($cue['end'] ?? null) || !is_string($cue['text'] ?? null)) {
                return null;
            }
            $dialogue[] = ['start' => $cue['start'], 'end' => $cue['end'], 'text' => $cue['text']];
        }
        $detection = null;
        $language = $raw['language'] ?? null;
        if (is_array($language)) {
            $detection = new LanguageDetection(
                Cast::toStringOrNull($language['language'] ?? null),
                Cast::toFloat($language['confidence'] ?? 0),
                Cast::toStringOrNull($language['runner_up'] ?? null),
                Cast::toFloat($language['runner_up_ratio'] ?? 0),
                LanguageEvidence::tryFrom(Cast::toString($language['evidence'] ?? '')) ?? LanguageEvidence::Unrecognized,
            );
        }
        return new self(
            Cast::toString($raw['track_key'] ?? ''),
            Cast::toString($raw['format'] ?? ''),
            Cast::toString($raw['signature'] ?? ''),
            $ends,
            $dialogue,
            Cast::toBool($raw['dialogue_available'] ?? false),
            Cast::toBool($raw['readable_text'] ?? false),
            Cast::toBool($raw['blank']),
            $detection,
        );
    }
}
