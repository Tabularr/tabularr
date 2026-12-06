<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Library\Extensions\ExtensionGroups;

/**
 * The extension groups, the libraries, and the library folders a rule's values can name here. A part
 * that is null is not known, and every name counts as one of it.
 */
final readonly class FilterValueChoices
{
    /**
     * @param (\Closure(): array<string, list<string>>)|null $extensionGroups The groups an
     *        `@group` value names, read when a rule names one.
     * @param array<string, int>|null $libraryIds Each library's id by its lowercased name.
     * @param array<string, int>|null $libraryFolderIds Each library folder's id by its {@see folderKey()}.
     */
    public function __construct(
        public ?\Closure $extensionGroups = null,
        public ?array $libraryIds = null,
        public ?array $libraryFolderIds = null,
    ) {}

    /**
     * @param array<string, int>|null $libraryIds
     * @param array<string, int>|null $libraryFolderIds
     */
    public static function ofGroups(ExtensionGroups $groups, ?array $libraryIds, ?array $libraryFolderIds = null): self
    {
        $merged = null;

        return new self(
            static function () use ($groups, &$merged): array {
                return $merged ??= $groups->getMergedGroups();
            },
            $libraryIds,
            $libraryFolderIds,
        );
    }

    /**
     * A folder's path as a typed path matches it: trimmed, with forward slashes and no slash at the
     * end, and in lower case, because a file's path matches its library's folder without regard to case.
     */
    public static function folderKey(string $path): string
    {
        return mb_strtolower(rtrim(PathNormalizer::toUnix(trim($path)), '/'));
    }

    /**
     * Each library folder's id by its {@see folderKey()}.
     *
     * @param array<int, array<string, mixed>> $librariesWithPaths libraries with their `paths`, each with an `id` and a `path`
     * @return array<string, int>
     */
    public static function libraryFolderIds(array $librariesWithPaths): array
    {
        $ids = [];
        foreach ($librariesWithPaths as $library) {
            foreach (is_array($library['paths'] ?? null) ? $library['paths'] : [] as $folder) {
                $id = Cast::toInt(is_array($folder) ? ($folder['id'] ?? 0) : 0);
                $path = is_array($folder) ? Cast::toString($folder['path'] ?? '') : '';
                if ($id > 0 && trim($path) !== '') {
                    $ids[self::folderKey($path)] = $id;
                }
            }
        }

        return $ids;
    }

    /**
     * Each library's id by its lowercased name.
     *
     * @param array<int, array<string, mixed>> $libraries
     * @return array<string, int>
     */
    public static function libraryIds(array $libraries): array
    {
        $ids = [];
        foreach ($libraries as $library) {
            $id = Cast::toInt($library['id'] ?? 0);
            $name = trim(Cast::toString($library['name'] ?? ''));
            if ($id > 0 && $name !== '') {
                $ids[strtolower($name)] = $id;
            }
        }

        return $ids;
    }
}
