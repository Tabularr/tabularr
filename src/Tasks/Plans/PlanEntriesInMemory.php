<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Core\Utils\PathNormalizer;

/**
 * The entries of a plan the run holds whole, as {@see PlanEntryIndex} gives them, for a run whose plan
 * was not read in pages, such as one a test or the command line launched with its entries. It groups
 * the entries once, when it is first asked.
 */
final class PlanEntriesInMemory implements PlanEntryIndex
{
    /** Entries one page of {@see pages()} holds. */
    private const int PAGE = 2_000;

    /** @var array<string, list<PlanEntryInterface>>|null the entries by the on-disk key of their path, in path order */
    private ?array $byPath = null;

    /** @var array<string, list<PlanEntryInterface>>|null the entries by the on-disk key of the folder they go into */
    private ?array $byDestination = null;

    /**
     * @param list<PlanEntryInterface> $entries in plan order
     * @param \Closure(PlanEntryInterface): ?string $folderOf the folder an entry's file goes into
     */
    public function __construct(private readonly array $entries, private readonly \Closure $folderOf) {}

    #[\Override]
    public function at(string $path): array
    {
        return $this->byPath()[PathNormalizer::onDiskKey($path)] ?? [];
    }

    #[\Override]
    public function pages(): \Generator
    {
        $page = [];
        foreach ($this->byPath() as $entries) {
            array_push($page, ...$entries);
            if (count($page) >= self::PAGE) {
                yield $page;
                $page = [];
            }
        }
        if ($page !== []) {
            yield $page;
        }
    }

    #[\Override]
    public function pagesBelow(string $folder): \Generator
    {
        $key = rtrim(PathNormalizer::onDiskKey($folder), '/');
        $page = [];
        foreach ($this->byPath() as $pathKey => $entries) {
            $pathKey = (string) $pathKey;
            if ($pathKey === $key || str_starts_with($pathKey, $key . '/')) {
                array_push($page, ...$entries);
            }
        }
        if ($page !== []) {
            yield $page;
        }
    }

    #[\Override]
    public function pathsIn(string $folder): array
    {
        $key = PathNormalizer::onDiskKey($folder);
        $paths = [];
        foreach ($this->byPath() as $entries) {
            foreach ($entries as $entry) {
                if (PathNormalizer::onDiskKey(dirname($entry->targetPath())) === $key) {
                    $paths[] = $entry->targetPath();
                }
            }
        }

        return $paths;
    }

    #[\Override]
    public function into(string $folder): array
    {
        if ($this->byDestination === null) {
            $this->byDestination = [];
            foreach ($this->entries as $entry) {
                $to = ($this->folderOf)($entry);
                if ($to !== null) {
                    $this->byDestination[PathNormalizer::onDiskKey($to)][] = $entry;
                }
            }
        }

        return $this->byDestination[PathNormalizer::onDiskKey($folder)] ?? [];
    }

    #[\Override]
    public function planned(array $paths): array
    {
        $byPath = $this->byPath();

        return array_values(array_filter($paths, static fn(string $path): bool => isset($byPath[PathNormalizer::onDiskKey($path)])));
    }

    #[\Override]
    public function failed(): bool
    {
        return false;
    }

    /** @return array<string, list<PlanEntryInterface>> */
    private function byPath(): array
    {
        if ($this->byPath === null) {
            $this->byPath = [];
            foreach ($this->entries as $entry) {
                $this->byPath[PathNormalizer::onDiskKey($entry->targetPath())][] = $entry;
            }
            ksort($this->byPath, SORT_STRING);
        }

        return $this->byPath;
    }
}
