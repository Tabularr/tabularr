<?php

declare(strict_types=1);

namespace Site\Release;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Reads a built release tree: its files, its size, and what in it would break once the
 * repository is out of reach.
 */
final readonly class ReleaseTree
{
    /**
     * @param string $root The tree's folder, which holds `public/`.
     */
    public function __construct(
        private string $root,
    ) {}

    /**
     * @return list<string> Every file in the tree, relative to it, with forward slashes.
     */
    public function files(): array
    {
        if (!is_dir($this->root)) {
            return [];
        }

        $paths = [];
        $walk  = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS));
        foreach ($walk as $file) {
            if ($file instanceof SplFileInfo && $file->isFile()) {
                $paths[] = str_replace('\\', '/', substr($file->getPathname(), strlen($this->root) + 1));
            }
        }
        sort($paths);

        return $paths;
    }

    public function bytes(): int
    {
        $bytes = 0;
        foreach ($this->files() as $path) {
            $bytes += (int) filesize($this->root . '/' . $path);
        }

        return $bytes;
    }

    /**
     * The files whose bytes name a folder, written with either slash or escaped as PHP and JSON
     * write it. The match ignores case, because Windows paths do.
     *
     * @return list<string>
     */
    public function filesNaming(string $folder): array
    {
        $plain   = str_replace('\\', '/', $folder);
        $needles = array_values(array_unique([
            $plain,
            str_replace('/', '\\', $plain),
            str_replace('/', '\\\\', $plain),
            str_replace('/', '\\/', $plain),
        ]));

        $found = [];
        foreach ($this->files() as $path) {
            $bytes = (string) file_get_contents($this->root . '/' . $path);
            foreach ($needles as $needle) {
                if (stripos($bytes, $needle) !== false) {
                    $found[] = $path;
                    break;
                }
            }
        }

        return $found;
    }

    /**
     * The URL paths among those given that name no file in the tree's `public/`.
     *
     * @param list<string> $paths Paths such as `/assets/site.css`.
     * @return list<string>
     */
    public function missingFromWebRoot(array $paths): array
    {
        $missing = [];
        foreach (array_unique($paths) as $path) {
            if (str_contains($path, '..') || !is_file($this->root . '/public' . $path)) {
                $missing[] = $path;
            }
        }
        sort($missing);

        return $missing;
    }

    /**
     * @return list<string> The URL paths the tree's stylesheets load through `url()`.
     */
    public function stylesheetFiles(): array
    {
        $paths = [];
        foreach ($this->files() as $path) {
            if (str_starts_with($path, 'public/') && str_ends_with($path, '.css')) {
                preg_match_all('~url\(\s*["\']?(/[^"\')?#]+)~', (string) file_get_contents($this->root . '/' . $path), $m);
                array_push($paths, ...$m[1]);
            }
        }

        return array_values(array_unique($paths));
    }
}
