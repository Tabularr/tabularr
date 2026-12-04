<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Core\Files\FittedFileName;
use App\Core\Files\NetworkShareLookup;
use App\Core\Process\WindowsLongPath;

/**
 * Builds a collision-free destination path by appending a numeric suffix.
 *
 * The single concern is the next free path when one is taken, so `/trash/Show/ep.mkv`
 * becomes `/trash/Show/ep_1.mkv`. A caller that moves a file into a shared destination,
 * such as the trash root, uses this so two files with the same basename never overwrite
 * each other.
 */
final class UniquePathBuilder
{
    /** Adds a storage suffix while keeping collision counters before the original extension. */
    public function buildUniquePathWithSuffix(string $path, string $suffix): string
    {
        return $this->firstUsable($path, $suffix, null)[0];
    }

    /**
     * {@see buildUniquePathWithSuffix()}, but a taken path that `$holdsTheSame` accepts is
     * answered instead of a free one, with true, so a caller about to copy a file can use a copy
     * an earlier run of it already made.
     *
     * @param callable(string): bool $holdsTheSame
     * @return array{string, bool} The path, and whether a file is already there.
     */
    public function buildUniquePathWithSuffixReusing(string $path, string $suffix, callable $holdsTheSame): array
    {
        return $this->firstUsable($path, $suffix, $holdsTheSame);
    }

    /**
     * The first of the path with the suffix, then the same with `_1`, `_2`, and on before the
     * extension, that is free or that `$holdsTheSame` accepts.
     *
     * @param (callable(string): bool)|null $holdsTheSame
     * @return array{string, bool}
     */
    private function firstUsable(string $path, string $suffix, ?callable $holdsTheSame): array
    {
        if ($suffix !== '' && str_ends_with($path, $suffix)) {
            $path = substr($path, 0, -strlen($suffix));
        }
        // The suffix is added to a name that may already be near the limit for one name, so a
        // name it would carry past the limit its folder counts is fitted, as a working name is.
        [$name, $extension] = $this->splitFilenameAndExtension(basename($path));
        $tail = ($extension === '' ? '' : '.' . $extension) . $suffix;
        $candidate = FittedFileName::fits(basename($path) . $suffix, new NetworkShareLookup()->nameLengthUnit(dirname($path)))
            ? $path . $suffix
            : dirname($path) . '/' . FittedFileName::fit('', $name, $tail);
        for ($counter = 1; ; $counter++) {
            if (!file_exists(WindowsLongPath::forPhp($candidate))) {
                return [$candidate, false];
            }
            if ($holdsTheSame !== null && $holdsTheSame($candidate)) {
                return [$candidate, true];
            }
            $candidate = dirname($path) . '/' . FittedFileName::fit('', $name . '_' . $counter, $tail);
        }
    }

    /** @return array{string, string} */
    public function splitFilenameAndExtension(string $basename): array
    {
        if ($basename === '') {
            return ['', ''];
        }

        if ($basename[0] === '.' && substr_count($basename, '.') === 1) {
            return [$basename, ''];
        }

        $position = strrpos($basename, '.');
        if ($position === false) {
            return [$basename, ''];
        }

        return [substr($basename, 0, $position), substr($basename, $position + 1)];
    }
}
