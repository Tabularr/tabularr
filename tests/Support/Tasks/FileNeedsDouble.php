<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Tasks\Batch\Contracts\ChecksFileNeedsInterface;
use App\Tasks\Batch\Models\MissingNeed;

/** A processor that says which files wait for Tesseract's English model, and counts how often it was asked. */
final class FileNeedsDouble implements ChecksFileNeedsInterface
{
    public int $asked = 0;

    /** @param array<string, string> $waiting */
    public function __construct(private readonly array $waiting, private readonly bool $missing) {}

    public function missingNeeds(): array
    {
        return $this->missing ? [new MissingNeed('eng', "Tesseract's English model is not installed", 'Press Install beside Tesseract on Settings → Media Tools.')] : [];
    }

    public function filesWaitingFor(array $paths, array $missing): array
    {
        $this->asked++;

        return array_intersect_key($this->waiting, array_flip($paths));
    }
}
