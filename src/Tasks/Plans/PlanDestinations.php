<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Core\Utils\PathNormalizer;

/**
 * The destinations of a move, copy, import, or upload plan, grouped by their folder once, so the
 * name check of each file reads only the names its own folder receives.
 *
 * Two folders are the same folder when {@see PathNormalizer::equalsOnDisk()} says so, letter case
 * included on a disk that ignores it, because the key of each group is the folder's
 * {@see PathNormalizer::onDiskKey()}. The names of a folder keep the plan's order.
 */
final readonly class PlanDestinations
{
    /** @param array<string, list<string>> $namesByFolder The names each folder receives, by the folder's on-disk key. */
    private function __construct(private array $namesByFolder) {}

    /** @param list<string> $paths The requested destinations, in plan order. */
    public static function of(array $paths): self
    {
        $namesByFolder = [];
        foreach ($paths as $path) {
            $namesByFolder[PathNormalizer::onDiskKey(dirname($path))][] = basename($path);
        }

        return new self($namesByFolder);
    }

    /**
     * The names the plan gives files in `$folder`, in plan order.
     *
     * @return list<string>
     */
    public function namesIn(string $folder): array
    {
        return $this->namesByFolder[PathNormalizer::onDiskKey($folder)] ?? [];
    }
}
