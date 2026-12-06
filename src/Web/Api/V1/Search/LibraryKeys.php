<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Search;

use App\Core\Utils\Cast;
use App\MediaTable\Presets\FilterValueChoices;

/**
 * The libraries a search condition names, by key in the API and by row id where a filter preset
 * stores them. A preset may also store a library by its name, which reads as that library.
 *
 * It holds the folders of the libraries too, because a Library Folder condition names a folder
 * by its path in the API and by its `library_paths` id in a preset. A preset may also store a
 * folder by its path, which reads as that folder.
 */
final readonly class LibraryKeys
{
    /**
     * @param array<string, int> $idsByKey
     * @param array<int, string> $keysById
     * @param array<string, int> $idsByName each library's id by its lowercased name
     * @param array<string, int> $folderIdsByPath each library folder's id by its {@see FilterValueChoices::folderKey()}
     * @param array<int, string> $folderPathsById each library folder's path by its id
     */
    private function __construct(
        private array $idsByKey,
        private array $keysById,
        private array $idsByName,
        private array $folderIdsByPath,
        private array $folderPathsById,
    ) {}

    /**
     * @param array<int, array<string, mixed>> $libraryRows rows with `id`, `config_key`, and `name`
     * @param array<int, array<string, mixed>> $librariesWithPaths libraries with their `paths`, each with an `id` and a `path`
     */
    public static function of(array $libraryRows, array $librariesWithPaths = []): self
    {
        $idsByKey = [];
        $keysById = [];
        $idsByName = [];
        foreach ($libraryRows as $row) {
            $id = Cast::toInt($row['id'] ?? 0);
            $key = Cast::toString($row['config_key'] ?? '');
            $name = strtolower(trim(Cast::toString($row['name'] ?? '')));
            if ($id < 1) {
                continue;
            }
            if ($key !== '') {
                $idsByKey[$key] = $id;
                $keysById[$id] = $key;
            }
            if ($name !== '') {
                $idsByName[$name] = $id;
            }
        }
        $folderPathsById = [];
        foreach ($librariesWithPaths as $library) {
            foreach (is_array($library['paths'] ?? null) ? $library['paths'] : [] as $folder) {
                $id = Cast::toInt(is_array($folder) ? ($folder['id'] ?? 0) : 0);
                $path = is_array($folder) ? trim(Cast::toString($folder['path'] ?? '')) : '';
                if ($id > 0 && $path !== '') {
                    $folderPathsById[$id] = $path;
                }
            }
        }

        return new self($idsByKey, $keysById, $idsByName, FilterValueChoices::libraryFolderIds($librariesWithPaths), $folderPathsById);
    }

    /** The row id the condition stores for a library key, or null for a key no library has. */
    public function idOf(string $key): ?int
    {
        return $this->idsByKey[$key] ?? null;
    }

    /** The key of the library a stored value names, by id or by name, or null when none has it. */
    public function keyOfStored(string $stored): ?string
    {
        $stored = trim($stored);
        $id = preg_match('/^[0-9]+$/', $stored) === 1 ? (int) $stored : ($this->idsByName[strtolower($stored)] ?? 0);

        return $this->keysById[$id] ?? null;
    }

    /**
     * The `library_paths` id the condition stores for a folder's path in this app's view, or null
     * when no library has that folder. The path matches without regard to case or a slash at its end.
     */
    public function folderIdOf(string $path): ?int
    {
        return $this->folderIdsByPath[FilterValueChoices::folderKey($path)] ?? null;
    }

    /**
     * The path, in this app's view, of the library folder a stored value names, by id or by path,
     * or null when no library has it.
     */
    public function folderPathOfStored(string $stored): ?string
    {
        $stored = trim($stored);
        $id = preg_match('/^[0-9]+$/', $stored) === 1 ? (int) $stored : ($this->folderIdOf($stored) ?? 0);

        return $this->folderPathsById[$id] ?? null;
    }
}
