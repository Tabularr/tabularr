<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Core\Utils\PathNormalizer;

/**
 * The paths a move or a rename changed, as the media managers and the media servers are told of them.
 *
 * A list held whole is given as it is, in its own order. The end of a move of a plan read in pages
 * gives the folders that moved whole, which are few, and the files a page at a time, so a move of
 * 200,000 files never holds its changes whole. It then answers whether a file came with the changes
 * from the run's own plan, which the media servers ask of every file in a title folder the move
 * reached, see {@see brought()}.
 *
 * @phpstan-type PathChange array{kind: string, oldPath: string, newPath: string}
 */
final class PathChanges
{
    /** @var array<string, true>|null The new paths of the changes a list held whole names, read the first time they are asked for. */
    private ?array $newPaths = null;

    /** @var PathChange|false|null The first change, false when there is none, read the first time it is asked for. */
    private array|false|null $first = null;

    /**
     * @param list<PathChange>|null $whole the changes held whole, or null when they come in pages
     * @param list<PathChange> $folders the folders that moved whole, of changes that come in pages
     * @param (\Closure(): iterable<list<PathChange>>)|null $filePages the files, a page at a time
     * @param (\Closure(string): bool)|null $broughtFile whether a file is at the new path of one of the files
     */
    private function __construct(
        private readonly ?array $whole,
        private readonly array $folders,
        private readonly ?\Closure $filePages,
        private readonly ?\Closure $broughtFile,
    ) {}

    /** @param list<PathChange> $changes */
    public static function of(array $changes): self
    {
        return new self($changes, [], null, null);
    }

    /**
     * Changes that come in pages: the folders that moved whole, then the files a page at a time.
     * `$broughtFile` says whether a file is at the new path of one of the files, as the run's plan
     * knows it, and is asked only about files.
     *
     * @param list<PathChange> $folders
     * @param \Closure(): iterable<list<PathChange>> $filePages
     * @param \Closure(string): bool $broughtFile
     */
    public static function inPages(array $folders, \Closure $filePages, \Closure $broughtFile): self
    {
        return new self(null, $folders, $filePages, $broughtFile);
    }

    /**
     * Every change a page at a time: a list held whole as one page, or the folders, then the files.
     *
     * @return \Generator<int, list<PathChange>>
     */
    public function pages(): \Generator
    {
        if ($this->whole !== null) {
            if ($this->whole !== []) {
                yield $this->whole;
            }

            return;
        }
        if ($this->folders !== []) {
            yield $this->folders;
        }
        yield from $this->filePages();
    }

    /**
     * The changes of folders, in their order.
     *
     * @return list<PathChange>
     */
    public function folders(): array
    {
        if ($this->whole === null) {
            return $this->folders;
        }

        return array_values(array_filter($this->whole, static fn(array $change): bool => $change['kind'] === 'folder'));
    }

    /**
     * The changes of files, a page at a time, in their order.
     *
     * @return \Generator<int, list<PathChange>>
     */
    public function filePages(): \Generator
    {
        if ($this->whole !== null) {
            $files = array_values(array_filter($this->whole, static fn(array $change): bool => $change['kind'] !== 'folder'));
            if ($files !== []) {
                yield $files;
            }

            return;
        }
        foreach (($this->filePages ?? static fn(): array => [])() as $page) {
            if ($page !== []) {
                yield $page;
            }
        }
    }

    /**
     * The first change, or null when there is none.
     *
     * @return PathChange|null
     */
    public function first(): ?array
    {
        if ($this->first === null) {
            $this->first = false;
            foreach ($this->pages() as $page) {
                $this->first = $page[0];
                break;
            }
        }

        return $this->first === false ? null : $this->first;
    }

    public function isEmpty(): bool
    {
        return $this->first() === null;
    }

    /**
     * The folders each change left and reached, each once, in the order of the changes.
     *
     * @return list<string>
     */
    public function changedFolders(): array
    {
        $folders = [];
        foreach ($this->pages() as $page) {
            foreach ($page as $change) {
                $isFolder = $change['kind'] === 'folder';
                $folders[$isFolder ? $change['oldPath'] : dirname($change['oldPath'])] = true;
                $folders[$isFolder ? $change['newPath'] : dirname($change['newPath'])] = true;
            }
        }

        return array_map(strval(...), array_keys($folders));
    }

    /**
     * Whether the file at `$path` came with the changes: it is at the new path of a change of a file, or
     * a folder between it and `$titleFolder` is the new path of a change of a folder.
     */
    public function brought(string $path, string $titleFolder): bool
    {
        $newPaths = $this->newPaths();
        $path = PathNormalizer::normalize($path);
        if (isset($newPaths[PathNormalizer::onDiskKey($path)]) || ($this->broughtFile !== null && ($this->broughtFile)($path))) {
            return true;
        }
        $path = dirname($path);
        while (strlen($path) > strlen($titleFolder)) {
            if (isset($newPaths[PathNormalizer::onDiskKey($path)])) {
                return true;
            }
            $path = dirname($path);
        }

        return false;
    }

    /** Whether `$path` is the new path of a change, as a title folder renamed whole is. */
    public function isNewPath(string $path): bool
    {
        return isset($this->newPaths()[PathNormalizer::onDiskKey(PathNormalizer::normalize($path))]);
    }

    /**
     * The new paths of the changes held here: every change of a list held whole, or the folders of
     * changes that come in pages, whose files the plan answers for.
     *
     * @return array<string, true>
     */
    private function newPaths(): array
    {
        if ($this->newPaths === null) {
            $this->newPaths = [];
            foreach ($this->whole ?? $this->folders as $change) {
                $this->newPaths[PathNormalizer::onDiskKey(PathNormalizer::normalize($change['newPath']))] = true;
            }
        }

        return $this->newPaths;
    }
}
