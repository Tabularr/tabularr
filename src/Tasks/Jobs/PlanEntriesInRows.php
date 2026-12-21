<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Tasks\Plans\PlanEntryIndex;
use App\Tasks\Plans\PlanEntryInterface;
use App\Tasks\Plans\PlanReadInPagesInterface;

/**
 * The entries of a run's plan as {@see PlanEntryIndex} gives them, read from the rows of
 * `job_plan_entries` a page at a time, so the run holds a page of a plan of any size.
 *
 * {@see at()} keeps the last page it read, which starts at the path it was asked for, because a run
 * works its files in the order of their path, so the next file's entry is most often on the same page.
 * A read that fails is logged, makes {@see failed()} say so, and answers as if no entry were there.
 */
final class PlanEntriesInRows implements PlanEntryIndex
{
    /** Entries one read gives back. */
    public const int PAGE = 2_000;

    /** @var array<string, list<PlanEntryInterface>> the entries of the page {@see at()} last read, by the key of their path */
    private array $page = [];

    /** The key of the page's first path, or null before {@see at()} read one. */
    private ?string $pageFrom = null;

    /** The key of the page's last path, or null when the page reaches the end of the plan. */
    private ?string $pageTo = null;

    private bool $failed = false;

    /**
     * @param class-string<PlanReadInPagesInterface> $planClass
     */
    public function __construct(
        private readonly JobPlanEntryRepository $rows,
        private readonly int $jobId,
        private readonly string $planClass,
        private readonly ResultHandler $resultHandler,
        private readonly int $pageSize = self::PAGE,
    ) {}

    #[\Override]
    public function at(string $path): array
    {
        $key = PathNormalizer::onDiskKey($path);
        $onPage = $this->pageFrom !== null && strcmp($key, $this->pageFrom) >= 0 && ($this->pageTo === null || strcmp($key, $this->pageTo) <= 0);
        if (!$onPage) {
            $read = $this->rows->pageByPath($this->jobId, [$key, -1], $this->pageSize)->log($this->resultHandler, __METHOD__);
            $rows = $this->rowsOf($read);
            $this->page = [];
            foreach ($this->typed($rows) as $i => $entry) {
                $this->page[$rows[$i]['path_key']][] = $entry;
            }
            $this->pageFrom = $key;
            $this->pageTo = count($rows) < $this->pageSize || $rows === [] ? null : $rows[count($rows) - 1]['path_key'];
        }

        return $this->page[$key] ?? [];
    }

    #[\Override]
    public function pages(): \Generator
    {
        $after = null;
        do {
            $rows = $this->rowsOf($this->rows->pageByPath($this->jobId, $after, $this->pageSize)->log($this->resultHandler, __METHOD__));
            if ($rows === []) {
                return;
            }
            $after = [$rows[count($rows) - 1]['path_key'], $rows[count($rows) - 1]['seq']];
            yield $this->typed($rows);
        } while (count($rows) === $this->pageSize);
    }

    #[\Override]
    public function pagesBelow(string $folder): \Generator
    {
        $key = PathNormalizer::onDiskKey($folder);
        $after = null;
        do {
            $rows = $this->rowsOf($this->rows->pageBelow($this->jobId, $key, $after, $this->pageSize)->log($this->resultHandler, __METHOD__));
            if ($rows === []) {
                return;
            }
            $after = [$rows[count($rows) - 1]['path_key'], $rows[count($rows) - 1]['seq']];
            yield $this->typed($rows);
        } while (count($rows) === $this->pageSize);
    }

    #[\Override]
    public function pathsIn(string $folder): array
    {
        $key = PathNormalizer::onDiskKey($folder);
        $paths = [];
        foreach ($this->pagesBelow($folder) as $entries) {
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
        return $this->typed($this->rowsOf($this->rows->into($this->jobId, PathNormalizer::onDiskKey($folder))->log($this->resultHandler, __METHOD__)));
    }

    #[\Override]
    public function planned(array $paths): array
    {
        $keys = [];
        foreach ($paths as $path) {
            $keys[PathNormalizer::onDiskKey($path)] = $path;
        }
        $found = [];
        foreach (array_chunk(array_keys($keys), 500) as $chunk) {
            foreach ($this->rowsOf($this->rows->atPaths($this->jobId, array_map('strval', $chunk))->log($this->resultHandler, __METHOD__)) as $row) {
                $found[$row['path_key']] = true;
            }
        }

        return array_values(array_filter($paths, static fn(string $path): bool => isset($found[PathNormalizer::onDiskKey($path)])));
    }

    #[\Override]
    public function failed(): bool
    {
        return $this->failed;
    }

    /**
     * @param Result<mixed> $read
     * @return list<array{seq: int, path_key: string, entry: array<string, mixed>}>
     */
    private function rowsOf(Result $read): array
    {
        if ($read->isFailure()) {
            $this->failed = true;

            return [];
        }
        /** @var list<array{seq: int, path_key: string, entry: array<string, mixed>}> $rows */
        $rows = $read->getValue();

        return $rows;
    }

    /**
     * The typed entries of rows, one for each row in the same order, or none when one is not an entry
     * of the plan, which marks the read as failed.
     *
     * @param list<array{seq: int, path_key: string, entry: array<string, mixed>}> $rows
     * @return list<PlanEntryInterface>
     */
    private function typed(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $typed = ($this->planClass)::entriesFromArray(array_column($rows, 'entry'))->log($this->resultHandler, __METHOD__);
        if ($typed->isFailure()) {
            $this->failed = true;

            return [];
        }
        /** @var list<PlanEntryInterface> $entries */
        $entries = $typed->getValue();

        return $entries;
    }
}
