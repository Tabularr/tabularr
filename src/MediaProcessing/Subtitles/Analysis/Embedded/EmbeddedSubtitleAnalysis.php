<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Analysis\Embedded;

use App\Core\Utils\Cast;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageDetection;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageEvidence;

/**
 * Compact parsed content retained independently of the extracted-file cache.
 *
 * `images` holds when each image of an image track, such as PGS, appears and disappears, which
 * the timing comparison of New Subtitles compares a subtitle with. It is null for a text track,
 * and for an image track analyzed before it was kept, which is analyzed again while its
 * extraction is still on disk.
 */
final readonly class EmbeddedSubtitleAnalysis
{
    /**
     * @param list<int> $ends
     * @param list<array{start:int,end:int,text:string}> $dialogue
     * @param list<array{0:int,1:int}>|null $images each image's start and end in milliseconds
     */
    public function __construct(
        public string $trackKey,
        public string $format,
        public string $signature,
        public array $ends,
        public array $dialogue,
        public bool $dialogueAvailable,
        public bool $readableText,
        public bool $placeholder,
        public ?LanguageDetection $language,
        public ?array $images = null,
    ) {}

    /**
     * The images as lines the timing comparison reads, with no text, or an empty list for a
     * text track.
     *
     * @return list<array{start:int,end:int,text:string}>
     */
    public function imageLines(): array
    {
        return array_map(static fn(array $image): array => ['start' => $image[0], 'end' => $image[1], 'text' => ''], $this->images ?? []);
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return ['track_key' => $this->trackKey, 'format' => $this->format, 'signature' => $this->signature,
            'ends' => $this->ends, 'dialogue' => $this->dialogue, 'dialogue_available' => $this->dialogueAvailable,
            'readable_text' => $this->readableText, 'placeholder' => $this->placeholder,
            'language' => $this->language === null ? null : ['language' => $this->language->language,
                'confidence' => $this->language->confidence, 'runner_up' => $this->language->runnerUp,
                'runner_up_ratio' => $this->language->runnerUpRatio, 'evidence' => $this->language->evidence->value],
            'images' => $this->images];
    }

    /** @param array<string,mixed> $raw */
    public static function fromArray(array $raw): ?self
    {
        if (!is_array($raw['ends'] ?? null) || !is_array($raw['dialogue'] ?? null)) {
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
        $images = null;
        if (is_array($raw['images'] ?? null)) {
            $images = [];
            foreach ($raw['images'] as $image) {
                if (!is_array($image) || !is_int($image[0] ?? null) || !is_int($image[1] ?? null)) {
                    return null;
                }
                $images[] = [$image[0], $image[1]];
            }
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
            Cast::toBool($raw['placeholder'] ?? false),
            $detection,
            $images,
        );
    }
}
