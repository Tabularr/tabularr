<?php

declare(strict_types=1);

namespace Site\View;

use Site\Changelog\ChangelogEntry;
use Site\Changelog\ChangelogVersion;

/**
 * What the changelog pages show: every version's highlights, or one version's full list.
 */
final readonly class ChangelogView
{
    /**
     * @param list<ChangelogVersion> $versions Every version, newest first.
     * @param ?ChangelogVersion $current The version whose full list the page shows, or null for the highlights.
     */
    public function __construct(
        public array $versions,
        public ?ChangelogVersion $current = null,
    ) {}

    /**
     * The kinds the kind filter offers: those the page shows, in changelog order.
     *
     * @return list<string>
     */
    public function kinds(): array
    {
        $kinds = [];
        if ($this->current !== null) {
            foreach ($this->current->entriesByKindAndCategory() as $kind => $_) {
                $kinds[$kind] = true;
            }

            return array_keys($kinds);
        }

        foreach ($this->versions as $version) {
            foreach ($version->highlightsByKind() as $kind => $_) {
                $kinds[$kind] = true;
            }
        }

        return array_keys($kinds);
    }

    /**
     * The link text that opens a version's full list, such as "Show all 2,040 changes in this version".
     */
    public static function showAll(ChangelogVersion $version): string
    {
        $count = count($version->entries);

        return $count === 1
            ? 'Show the one change in this version'
            : 'Show all ' . number_format($count) . ' changes in this version';
    }

    /**
     * The classes of an entry row: gold for a security fix, one column for an entry with no area.
     */
    public static function entryClass(ChangelogEntry $entry, bool $withArea): string
    {
        return 'release-entry'
            . ($entry->kind === 'Security' ? ' security' : '')
            . ($withArea && $entry->category !== null ? '' : ' no-area');
    }

    public static function kindKey(string $kind): string
    {
        return strtolower($kind);
    }
}
