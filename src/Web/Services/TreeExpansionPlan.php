<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Database\NaturalCollation;

/**
 * Which folders a tree's Expand All opens under a folder, top down, within a number of rows.
 *
 * It reads the folders below the folder with how many files each holds directly, in the order
 * the tree lists them, as TreeRepository::fetchFolderStructure() gives them. A folder that
 * holds only folders is not among them and comes from the paths below it. The folder itself
 * opens first. Its folders then open whole, one after another, while their rows fit. The first
 * one that does not fit opens as far as its own rows fit, the same way, and the expansion stops
 * there, with every folder after it closed. The rows are the folders' own rows and the files
 * of the open folders, which is what the tree shows.
 *
 * The browser fetches what opens in parts of at most PART_ROWS rows, one request after another,
 * so a higher row limit never makes one request hold more. A part is a run of the layout in
 * the tree's order, and a folder's own files never span two parts, which is why a folder that
 * holds more than PART_ROWS files of its own does not fit, whatever the limit.
 */
final class TreeExpansionPlan
{
    /**
     * The most rows one answer of an expansion holds. An answer holds about 20 KB of memory a
     * row whatever the columns, so 5,000 rows take about half of the default 256 MB a request
     * may use and answer in two seconds. 10,000 rows of 41 columns ran out of it.
     */
    public const int PART_ROWS = 5000;

    /** @var array<string, list<string>> each folder's folders, by path, in the tree's order */
    private readonly array $children;

    /** @var array<string, int> each folder's own files, by path */
    private readonly array $files;

    /** @var array<string, int> the rows below each folder when everything in it is open */
    private array $sizes = [];

    /** @var array<string, int> the most files of its own any folder in each folder holds, the folder too */
    private array $widest = [];

    /** @var array<string, true> the folders that open */
    private array $open = [];

    /** The folder the expansion stopped at, closed or open only in part, or '' when it did not stop. */
    private string $stoppedAt = '';

    private int $room;

    private bool $stopped = false;

    /**
     * @param string $root the folder that expands, without a trailing slash
     * @param int $rootFiles how many files the folder holds directly
     * @param list<array{directory: string, count: int}> $structure
     * @param bool $naturalSort orders each folder's folders by NaturalCollation, as the tree does
     * @param int $room the most rows the expansion may add
     */
    public function __construct(
        private readonly string $root,
        int $rootFiles,
        array $structure,
        bool $naturalSort,
        int $room,
    ) {
        $children = [$root => []];
        $files = [$root => max(0, $rootFiles)];
        $prefix = $root . '/';
        foreach ($structure as $folder) {
            $directory = $folder['directory'];
            if (!str_starts_with($directory, $prefix) || $directory === $prefix) {
                continue;
            }
            $parent = $root;
            foreach (explode('/', substr($directory, strlen($prefix))) as $name) {
                if ($name === '') {
                    break;
                }
                $path = $parent . '/' . $name;
                if (!isset($children[$path])) {
                    $children[$path] = [];
                    $files[$path] = 0;
                    $children[$parent][] = $path;
                }
                $parent = $path;
            }
            $files[$parent] += max(0, $folder['count']);
        }
        if ($naturalSort) {
            foreach ($children as $path => $list) {
                usort($list, static fn(string $a, string $b): int => NaturalCollation::compare(self::name($a), self::name($b)));
                $children[$path] = $list;
            }
        }
        $this->children = $children;
        $this->files = $files;
        $this->room = $room;
        $this->measure($root);
        $this->room -= $this->listing($root);
        $this->open[$root] = true;
        $this->openWithin($root);
    }

    /** The rows below the folder when everything in it is open. */
    public function totalRows(): int
    {
        return $this->sizes[$this->root];
    }

    /** The rows the expansion shows below the folder. */
    public function plannedRows(): int
    {
        $rows = 0;
        foreach (array_keys($this->open) as $path) {
            $rows += $this->listing($path);
        }

        return $rows;
    }

    /** Whether the expansion stopped before it opened everything. */
    public function stopped(): bool
    {
        return $this->stopped;
    }

    /**
     * Whether the expansion stopped at a folder that holds more than PART_ROWS files of its
     * own, which no limit opens, rather than at the limit.
     */
    public function stoppedAtLargeFolder(): bool
    {
        return $this->stoppedAt !== '' && $this->files[$this->stoppedAt] > self::PART_ROWS;
    }

    /** The folder the expansion stopped at, or '' when it opened everything. */
    public function stoppedAt(): string
    {
        return $this->stoppedAt;
    }

    /**
     * The layout cut into parts of at most PART_ROWS rows each, in order. A folder entry is one
     * row and a files entry is as many rows as the folder's own files, and an entry is never
     * cut, so a part holds fewer rows when the next entry does not fit in what is left. A plan
     * that shows nothing has one empty part.
     *
     * @return list<list<array{kind: 'folder', path: string, name: string, parent: string, level: int, open: bool}|array{kind: 'files', path: string, level: int}>>
     */
    public function parts(): array
    {
        $parts = [];
        $part = [];
        $rows = 0;
        foreach ($this->layout() as $entry) {
            $cost = $entry['kind'] === 'folder' ? 1 : $this->files[$entry['path']];
            if ($part !== [] && $rows + $cost > self::PART_ROWS) {
                $parts[] = $part;
                $part = [];
                $rows = 0;
            }
            $part[] = $entry;
            $rows += $cost;
        }
        $parts[] = $part;

        return $parts;
    }

    /** How many files of its own a folder of the plan holds, 0 for a path the plan does not hold. */
    public function filesOf(string $path): int
    {
        return $this->files[$path] ?? 0;
    }

    /**
     * The folders that open, the expanding folder first, each with files of its own or not.
     *
     * @return list<string>
     */
    public function openFolders(): array
    {
        return array_keys($this->open);
    }

    /**
     * The open folders that hold files of their own, whose files the tree lists.
     *
     * @return list<string>
     */
    public function foldersWithFiles(): array
    {
        return array_values(array_filter(array_keys($this->open), fn(string $path): bool => $this->files[$path] > 0));
    }

    /** How many files the open folders hold between them. */
    public function plannedFiles(): int
    {
        $files = 0;
        foreach (array_keys($this->open) as $path) {
            $files += $this->files[$path];
        }

        return $files;
    }

    /**
     * What the tree shows below the expanding folder, in its order: each folder, followed when
     * it opens by what it shows, and after an open folder's folders the place of its own files.
     * The expanding folder's files come last. A level counts from 1 for its folders, and a
     * folder's files sit one level below the folder.
     *
     * @return list<array{kind: 'folder', path: string, name: string, parent: string, level: int, open: bool}|array{kind: 'files', path: string, level: int}>
     */
    public function layout(): array
    {
        $out = [];
        $this->walk($this->root, 1, $out);

        return $out;
    }

    /** Whether a folder opens. */
    public function isOpen(string $path): bool
    {
        return isset($this->open[$path]);
    }

    /**
     * @param list<array{kind: 'folder', path: string, name: string, parent: string, level: int, open: bool}|array{kind: 'files', path: string, level: int}> $out
     */
    private function walk(string $path, int $level, array &$out): void
    {
        foreach ($this->children[$path] as $child) {
            $open = isset($this->open[$child]);
            $out[] = ['kind' => 'folder', 'path' => $child, 'name' => self::name($child), 'parent' => $path, 'level' => $level, 'open' => $open];
            if ($open) {
                $this->walk($child, $level + 1, $out);
            }
        }
        if ($this->files[$path] > 0) {
            $out[] = ['kind' => 'files', 'path' => $path, 'level' => $level];
        }
    }

    /** The rows a folder shows when it opens: its folders and its own files. */
    private function listing(string $path): int
    {
        return count($this->children[$path]) + $this->files[$path];
    }

    /** Counts the rows below every folder, and the most files of its own one holds, from the deepest up. */
    private function measure(string $path): int
    {
        $size = $this->listing($path);
        $widest = $this->files[$path];
        foreach ($this->children[$path] as $child) {
            $size += $this->measure($child);
            $widest = max($widest, $this->widest[$child]);
        }
        $this->sizes[$path] = $size;
        $this->widest[$path] = $widest;

        return $size;
    }

    /**
     * Opens an open folder's folders whole while they fit. The first that does not fit opens as
     * far as its own rows fit, and nothing after it opens, here or in any folder above. A folder
     * fits only when none in it holds more files of its own than one part holds.
     */
    private function openWithin(string $path): void
    {
        foreach ($this->children[$path] as $child) {
            if ($this->sizes[$child] <= $this->room && $this->widest[$child] <= self::PART_ROWS) {
                $this->openWhole($child);
                $this->room -= $this->sizes[$child];
                continue;
            }
            $this->stopped = true;
            $this->stoppedAt = $child;
            if ($this->listing($child) <= $this->room && $this->files[$child] <= self::PART_ROWS) {
                $this->room -= $this->listing($child);
                $this->open[$child] = true;
                $this->openWithin($child);
            }
            return;
        }
    }

    private function openWhole(string $path): void
    {
        $this->open[$path] = true;
        foreach ($this->children[$path] as $child) {
            $this->openWhole($child);
        }
    }

    private static function name(string $path): string
    {
        $cut = strrpos($path, '/');

        return $cut === false ? $path : substr($path, $cut + 1);
    }
}
