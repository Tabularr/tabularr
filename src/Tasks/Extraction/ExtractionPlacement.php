<?php

declare(strict_types=1);

namespace App\Tasks\Extraction;

use App\Tasks\Batch\Results\OutputKind;

/** Describes the destination and identity of extracted files for one run. */
final readonly class ExtractionPlacement
{
    public function __construct(
        public string $destination,
        public bool $hidden,
        public OutputKind $kind,
    ) {}

    public function folderFor(string $source): string
    {
        return $this->destination === '' ? dirname($source) : $this->destination;
    }
}
