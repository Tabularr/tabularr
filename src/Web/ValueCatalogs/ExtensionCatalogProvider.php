<?php

declare(strict_types=1);

namespace App\Web\ValueCatalogs;

use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\ValueCatalog;
use App\Library\Exclusions\ExtensionListParser;
use App\Library\Extensions\ExtensionGroupService;
use App\Web\Repositories\FileExtensionCountRepository;

/**
 * The extension groups as `@group` entries, then the extensions of every group, ranked by the
 * files the library holds. A group name such as `video` is an alias of each of its
 * extensions, and a group entry carries its extensions as members. A member reads as
 * {@see ExtensionListParser} expands it, lowercase and without a leading dot, so a group
 * saved as `.ASS` offers `ass`.
 */
final class ExtensionCatalogProvider implements ValueCatalogProvider
{
    public function __construct(
        private readonly ExtensionGroupService        $groups,
        private readonly FileExtensionCountRepository $fileExtensions,
    ) {}

    #[\Override]
    public function catalog(): ValueCatalog
    {
        return ValueCatalog::Extension;
    }

    #[\Override]
    public function supplied(): array
    {
        $merged = array_map(self::members(...), $this->groups->getMergedGroups());
        $groupsOf = [];
        foreach ($merged as $group => $extensions) {
            foreach ($extensions as $extension) {
                $groupsOf[$extension][] = (string) $group;
            }
        }
        ksort($merged, SORT_STRING);
        $entries = [];
        foreach ($merged as $group => $extensions) {
            $count = count($extensions);
            $entries[] = new CatalogEntry('@' . $group, '@' . $group, [], $extensions, CountFormatter::withNoun($count, 'extension', 'extensions'));
        }
        foreach ($groupsOf as $extension => $groups) {
            $entries[] = new CatalogEntry((string) $extension, (string) $extension, $groups);
        }

        return $entries;
    }

    /**
     * @param list<string> $extensions
     * @return list<string>
     */
    private static function members(array $extensions): array
    {
        $members = array_map(static fn(string $extension): string => ltrim(strtolower(trim($extension)), '.'), $extensions);

        return array_values(array_unique(array_filter($members, static fn(string $member): bool => $member !== '')));
    }

    #[\Override]
    public function library(): Result
    {
        $read = $this->fileExtensions->extensions();
        if ($read->isFailure()) {
            return $read;
        }

        /** @var Result<list<string>> $result */
        $result = Result::successWithArray(array_column($read->getValue(), 'extension'));
        return $result;
    }
}
