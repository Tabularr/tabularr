<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Core\Platform\HostPlatform;

/**
 * A set of folders that answers whether a path is one of them or lies under one, compared as this
 * host's filesystem compares names, so `D:/TV` and `d:/tv` are one folder on Windows.
 *
 * It keys each folder once when it is built, and a question keys the path once and looks up the path
 * and each folder above it, so asking about many paths costs a few lookups for each path however many
 * folders the set holds. Comparing every path with every folder and keying both each time made a lab
 * scan's check of 570,523 changed files against one media server's folders take 237 s.
 */
final readonly class FolderRoots
{
    /**
     * @param array<string, true> $keys each folder's key, without a trailing slash
     * @param bool $holdsAll whether a folder is the filesystem's root, which every path lies under
     */
    private function __construct(
        private array        $keys,
        private bool         $holdsAll,
        private HostPlatform $platform,
    ) {}

    /**
     * The set of `$folders`, each as any route to a folder may spell it. A blank entry names no
     * folder and is left out.
     *
     * @param list<string> $folders
     */
    public static function of(array $folders, ?HostPlatform $platform = null): self
    {
        $platform ??= HostPlatform::current();
        $keys = [];
        $holdsAll = false;
        foreach ($folders as $folder) {
            if (PathNormalizer::isBlank($folder)) {
                continue;
            }
            $key = rtrim(PathNormalizer::onDiskKey($folder, $platform), '/');
            if ($key === '') {
                $holdsAll = true;
                continue;
            }
            $keys[$key] = true;
        }

        return new self($keys, $holdsAll, $platform);
    }

    /** Whether the set holds no folder, so it holds no path either. */
    public function isEmpty(): bool
    {
        return $this->keys === [] && !$this->holdsAll;
    }

    /** Whether `$path` is one of the folders or lies under one. */
    public function holds(string $path): bool
    {
        if ($this->holdsAll) {
            return true;
        }
        if ($this->keys === []) {
            return false;
        }
        $key = PathNormalizer::onDiskKey($path, $this->platform);
        while ($key !== '') {
            if (isset($this->keys[$key])) {
                return true;
            }
            $slash = strrpos($key, '/');
            if ($slash === false) {
                return false;
            }
            $key = substr($key, 0, $slash);
        }

        return false;
    }
}
