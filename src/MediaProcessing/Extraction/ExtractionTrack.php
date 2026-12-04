<?php

declare(strict_types=1);

namespace App\MediaProcessing\Extraction;

/** Carries confirmed source identity and expected output metadata for one track. */
final readonly class ExtractionTrack
{
    public function __construct(
        public int $id,
        public int $number,
        public string $kind,
        public ?string $uid,
        public string $codecId,
        public string $language,
        public ?float $duration,
        public string $label,
        public ?string $nameLanguage = null,
        public string $codecName = '',
    ) {}
}
