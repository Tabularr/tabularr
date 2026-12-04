<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Files\DiskQuestions;
use App\Core\Files\MountTable;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MonotonicClock;
use Override;
use Tests\Support\Files\InProcessDiskQuestions;

/**
 * An {@see UnreachableRootGuard} that remembers every probe it was told about.
 *
 * A caller that probes but never calls `recordProbe()` still answers correctly and never
 * marks the root, so the second row pays the timeout again and every test about the bound
 * passes. This is what pins that the reporting half happened.
 */
final class RecordingUnreachableRootGuard extends UnreachableRootGuard
{
    /** @var list<array{path: string, elapsedMs: float}> */
    public array $recorded = [];

    /** A share is asked in this process unless the test hands in its own questions. */
    public function __construct(LoggerInterface $logger, MonotonicClock $clock, MountTable $mountTable = new MountTable(), ?DiskQuestions $disk = null)
    {
        parent::__construct($logger, $clock, $disk ?? new InProcessDiskQuestions(), $mountTable);
    }

    #[Override]
    public function recordProbe(string $path, float $elapsedMs): void
    {
        $this->recorded[] = ['path' => $path, 'elapsedMs' => $elapsedMs];
        parent::recordProbe($path, $elapsedMs);
    }

    /** @return list<string> just the paths, in the order they were recorded. */
    public function recordedPaths(): array
    {
        return array_column($this->recorded, 'path');
    }
}
