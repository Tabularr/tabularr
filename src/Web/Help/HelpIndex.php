<?php

declare(strict_types=1);

namespace App\Web\Help;

use App\Core\Utils\Cast;
use App\Web\Config\Icon;

/**
 * Every shipped help page, by section and group in the order the website's menu gives.
 */
final readonly class HelpIndex
{
    /**
     * @param list<HelpSection> $sections
     */
    public function __construct(
        public array $sections,
    ) {}

    /**
     * Reads the index `tools/build-help.php` writes. A malformed entry is left out.
     *
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $sections = [];
        foreach (Cast::toList($data['sections'] ?? []) as $section) {
            if (!is_array($section)) {
                continue;
            }
            $sectionTitle = Cast::toString($section['title'] ?? '');
            $groups = [];
            foreach (Cast::toList($section['groups'] ?? []) as $group) {
                if (!is_array($group)) {
                    continue;
                }
                $groupTitle = Cast::toString($group['title'] ?? '');
                $pages = [];
                foreach (Cast::toList($group['pages'] ?? []) as $page) {
                    $entry = is_array($page) ? HelpPageEntry::fromArray($page, $sectionTitle, $groupTitle) : null;
                    if ($entry !== null) {
                        $pages[] = $entry;
                    }
                }
                $groups[] = new HelpGroup(
                    Cast::toString($group['slug'] ?? ''),
                    $groupTitle,
                    Cast::toString($group['description'] ?? ''),
                    Icon::tryFrom(Cast::toString($group['icon'] ?? '')) ?? Icon::Help,
                    $pages,
                    is_array($group['overview'] ?? null) ? HelpPageEntry::fromArray($group['overview'], $sectionTitle, $groupTitle) : null,
                );
            }
            $sections[] = new HelpSection(Cast::toString($section['slug'] ?? ''), $sectionTitle, $groups);
        }

        return new self($sections);
    }

    /**
     * A page by its path, or a group's own page by the group's path.
     */
    public function find(string $path): ?HelpPageEntry
    {
        foreach ($this->pages() as $page) {
            if ($page->path === $path) {
                return $page;
            }
        }
        foreach ($this->sections as $section) {
            foreach ($section->groups as $group) {
                if ($group->overview?->path === $path) {
                    return $group->overview;
                }
            }
        }

        return null;
    }

    /**
     * The page a topic opens and the anchor it opens at, or null when no page claims the topic.
     *
     * @return array{page: HelpPageEntry, anchor: string}|null
     */
    public function claim(string $topic): ?array
    {
        foreach ($this->pages() as $page) {
            foreach ($page->help as $entry) {
                $parsed = HelpTopic::parse($entry);
                if ($parsed !== null && $parsed['topic'] === $topic) {
                    return ['page' => $page, 'anchor' => $parsed['anchor']];
                }
            }
        }

        return null;
    }

    /**
     * Every topic a page claims, without its anchor, which draws a help button.
     *
     * @return list<string>
     */
    public function topics(): array
    {
        $topics = [];
        foreach ($this->pages() as $page) {
            foreach ($page->help as $entry) {
                $parsed = HelpTopic::parse($entry);
                if ($parsed !== null) {
                    $topics[] = $parsed['topic'];
                }
            }
        }

        return array_values(array_unique($topics));
    }

    /**
     * Every page in reading order.
     *
     * @return list<HelpPageEntry>
     */
    public function pages(): array
    {
        $pages = [];
        foreach ($this->sections as $section) {
            foreach ($section->groups as $group) {
                array_push($pages, ...$group->pages);
            }
        }

        return $pages;
    }

    /**
     * The pages whose header gives a place in the Start here list, in that order.
     *
     * @return list<HelpPageEntry>
     */
    public function startPages(): array
    {
        $pages = array_values(array_filter($this->pages(), static fn(HelpPageEntry $page): bool => $page->start !== null));
        usort($pages, static fn(HelpPageEntry $a, HelpPageEntry $b): int => $a->start <=> $b->start);

        return $pages;
    }

    /** The group a page or a group's own page belongs to, by its path. */
    public function groupOf(string $path): ?HelpGroup
    {
        foreach ($this->sections as $section) {
            foreach ($section->groups as $group) {
                if ($group->overview?->path === $path || self::pageIn($group, $path) !== null) {
                    return $group;
                }
            }
        }

        return null;
    }

    /**
     * The pages above a page, outermost first: its group's own page, then the page it sits under.
     *
     * @return list<HelpPageEntry>
     */
    public function ancestors(string $path): array
    {
        $group = $this->groupOf($path);
        $page  = $group === null ? null : self::pageIn($group, $path);
        if ($group === null || $page === null) {
            return [];
        }

        $ancestors = $group->overview === null ? [] : [$group->overview];
        foreach ($group->pages as $candidate) {
            if ($page->parent !== '' && str_ends_with($candidate->path, '/' . $page->parent)) {
                $ancestors[] = $candidate;
            }
        }

        return $ancestors;
    }

    /**
     * The pages before and after a page in its section, as the website's pager gives them. A
     * group's own page has neither.
     *
     * @return array{?HelpPageEntry, ?HelpPageEntry}
     */
    public function neighbors(string $path): array
    {
        foreach ($this->sections as $section) {
            $pages = array_merge(...array_map(static fn(HelpGroup $group): array => $group->pages, $section->groups));
            foreach ($pages as $at => $page) {
                if ($page->path === $path) {
                    return [$pages[$at - 1] ?? null, $pages[$at + 1] ?? null];
                }
            }
        }

        return [null, null];
    }

    private static function pageIn(HelpGroup $group, string $path): ?HelpPageEntry
    {
        foreach ($group->pages as $page) {
            if ($page->path === $path) {
                return $page;
            }
        }

        return null;
    }
}
