<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Recipe;

use App\Tasks\TrackEdit\TrackFlagEdit;

/**
 * Explicit edits owned by a change step. Leave never claims a property.
 */
final readonly class TrackEdits
{
    /**
     * @param list<array{operation:string, value?:string|null, pattern?:string, replacement?:string, flags?:string}> $titleTransforms
     * @param array<string, TrackFlagEdit> $flags
     */
    public function __construct(
        public string $disposition = 'leave',
        public string $languageOperation = 'leave',
        public ?string $languageValue = null,
        public string $baseTitleOperation = 'leave',
        public ?string $baseTitleValue = null,
        public array $titleTransforms = [],
        public array $flags = [],
    ) {}

    public function flag(string $name): TrackFlagEdit
    {
        return $this->flags[$name] ?? TrackFlagEdit::Leave;
    }
}
