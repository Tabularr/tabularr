<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Core\Files\HeldOutputTemps;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;

/** A held list a test names, or one that cannot be read. */
final readonly class FixedHeldOutputTemps implements HeldOutputTemps
{
    /** @param list<string> $paths */
    public function __construct(private array $paths, private bool $unreadable = false) {}

    public function heldPathKeys(): Result
    {
        if ($this->unreadable) {
            return Result::databaseFailure('staged_outputs could not be read');
        }

        $keys = [];
        foreach ($this->paths as $path) {
            $keys[PathNormalizer::onDiskKey($path)] = true;
        }

        return Result::successWithArray($keys);
    }
}
