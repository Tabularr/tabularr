<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * A destination name and its measured sizes, including the paired sidecar budget. The name's own
 * lengths are in the {@see NameLengthUnit} its folder counts, and the path's in UTF-16 units.
 */
final readonly class FittedMediaName
{
    public function __construct(
        public string $name,
        public bool $shortened,
        public int $nameLength,
        public int $clientPathUnits,
        public int $reservedNameLength,
        public int $reservedPathUnits,
    ) {}
}
