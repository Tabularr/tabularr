<?php

declare(strict_types=1);

namespace App\Library\Exclusions;

use App\Config\Config;
use App\Core\Files\TempDirectoryNames;
use App\Core\Utils\PathNormalizer;

/**
 * The Temp, Trash, and Transcode Directories, where one lies inside a library or a work folder.
 *
 * The built-in names, `.trash` and `.tmp`, are left out by name. A folder a person chose can
 * have any name, so it is left out by its path, as each library that holds it spells it. A
 * library or work folder path at or below a chosen folder keeps its files, so a wrong setting
 * hides no library. Where a folder is a library's own folder, only what the app makes in it by
 * name is left out.
 */
final readonly class AppFolderRule
{
    /**
     * @param list<string> $folders the folders left out, in {@see PathNormalizer::onDiskKey()} form
     * @param list<string> $kept the library and work folder paths at or below one, in that form
     * @param list<string> $sharedTemp the paths the Temp Directory is, in that form
     */
    private function __construct(private array $folders, private array $kept, private array $sharedTemp) {}

    /**
     * The rule of these places, or null when no folder lies at or in a library.
     *
     * @param array<string, AppFolderPlace> $places by the value of the {@see AppFolder}
     * @param list<string> $roots the library and work folder paths
     */
    public static function of(array $places, array $roots): ?self
    {
        $folders = [];
        foreach ($places as $place) {
            array_push($folders, ...$place->inside);
        }
        foreach ($places[AppFolder::Transcode->value]->same ?? [] as $root) {
            $folders[] = $root . '/' . Config::HLS_IN_CHOSEN_FOLDER;
        }
        $folders = array_values(array_unique(array_map(PathNormalizer::onDiskKey(...), $folders)));
        $sharedTemp = array_map(PathNormalizer::onDiskKey(...), $places[AppFolder::Temp->value]->same ?? []);
        if ($folders === [] && $sharedTemp === []) {
            return null;
        }

        return new self(
            $folders,
            array_values(array_filter(
                array_map(PathNormalizer::onDiskKey(...), $roots),
                static fn(string $root): bool => array_any($folders, static fn(string $folder): bool => self::holds($folder, $root)),
            )),
            $sharedTemp,
        );
    }

    /** Whether this file or folder is the app's own, or lies inside a folder that is. */
    public function covers(string $path): bool
    {
        $key = PathNormalizer::onDiskKey($path);
        foreach ($this->sharedTemp as $root) {
            if (str_starts_with($key, $root . '/') && TempDirectoryNames::isScratchDirectoryName(explode('/', substr($key, strlen($root) + 1))[0])) {
                return true;
            }
        }

        return array_any($this->folders, static fn(string $folder): bool => self::holds($folder, $key))
            && !array_any($this->kept, static fn(string $root): bool => self::holds($root, $key));
    }

    private static function holds(string $folder, string $key): bool
    {
        return $key === $folder || str_starts_with($key, rtrim($folder, '/') . '/');
    }
}
