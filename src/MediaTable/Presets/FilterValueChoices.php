<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

use App\Core\Utils\Cast;
use App\Library\Extensions\ExtensionGroups;

/**
 * The extension groups and the libraries a rule's values can name here. A part that is null is not
 * known, and every name counts as one of it.
 */
final readonly class FilterValueChoices
{
    /**
     * @param (\Closure(): array<string, list<string>>)|null $extensionGroups The groups an
     *        `@group` value names, read when a rule names one.
     * @param array<string, int>|null $libraryIds Each library's id by its lowercased name.
     */
    public function __construct(
        public ?\Closure $extensionGroups = null,
        public ?array $libraryIds = null,
    ) {}

    /** @param array<string, int>|null $libraryIds */
    public static function ofGroups(ExtensionGroups $groups, ?array $libraryIds): self
    {
        $merged = null;

        return new self(
            static function () use ($groups, &$merged): array {
                return $merged ??= $groups->getMergedGroups();
            },
            $libraryIds,
        );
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
