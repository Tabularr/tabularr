<?php

declare(strict_types=1);

namespace Site\Content;

use League\CommonMark\Extension\FrontMatter\Data\SymfonyYamlFrontMatterParser;
use League\CommonMark\Extension\FrontMatter\Exception\InvalidFrontMatterException;
use League\CommonMark\Extension\FrontMatter\FrontMatterParser;
use Site\Markdown\RenderedPage;
use Site\Menu\Menu;
use Site\Menu\MenuGroup;
use Site\Releases\Releases;

/**
 * Builds the menu from the content folder, and lists every header problem it meets.
 *
 * A section is a folder named in `Menu::SECTIONS`, a group is a folder inside it that holds
 * `_group.md`, and a page is any other Markdown file in a group. A page with a bad header is
 * left out of the menu and reported.
 *
 * @phpstan-import-type MenuArray from Menu
 */
final readonly class ContentScanner
{
    public const string GROUP_FILE = MenuGroup::GROUP_FILE;

    /** A folder or file name that becomes a URL segment. */
    private const string SLUG = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    private FrontMatterParser $frontMatter;

    /**
     * @param bool|null $repositoryLive Whether a page shows the package repository, or null for
     *                                  what `releases.yaml` says.
     */
    public function __construct(
        private string $contentDir,
        private ?bool $repositoryLive = null,
    ) {
        $this->frontMatter = new FrontMatterParser(new SymfonyYamlFrontMatterParser());
    }

    /**
     * `start` holds each page's place in the app's Start here list, by its file, for a page that
     * has one. `groups` holds each group's description, icon and task category, by its section
     * and slug, such as `guides/getting-started`. The help build reads both, and the menu
     * carries the icon and the category too.
     *
     * @return array{menu: MenuArray, problems: list<string>, covers: array<string, list<string>>, help: array<string, list<string>>, start: array<string, int>, groups: array<string, array{description: string, icon: string, category: string}>}
     */
    public function scan(): array
    {
        $menu     = [];
        $problems = [];
        $covers   = [];
        $help     = [];
        $start    = [];
        $details  = [];
        foreach (array_keys(Menu::SECTIONS) as $section) {
            $groups = [];
            foreach ($this->folders($this->contentDir . '/' . $section) as $groupSlug) {
                if (preg_match(self::SLUG, $groupSlug) !== 1) {
                    $problems[] = $section . '/' . $groupSlug . ' has a folder name that is not lowercase words joined by hyphens';
                    continue;
                }

                $groupFile = $section . '/' . $groupSlug . '/' . self::GROUP_FILE;
                $pages     = $this->markdownFiles($section . '/' . $groupSlug);
                if (!is_file($this->contentDir . '/' . $groupFile)) {
                    foreach ($pages as $page) {
                        $problems[] = $section . '/' . $groupSlug . '/' . $page . ' is in a folder with no ' . self::GROUP_FILE;
                    }
                    continue;
                }

                $group = $this->header($groupFile, PageHeader::GROUP_KEYS, $problems);
                if ($group === null) {
                    continue;
                }

                $details[$section . '/' . $groupSlug] = ['description' => $group->description, 'icon' => $group->icon, 'category' => $group->taskCategory];
                $groups[] = [
                    'slug'        => $groupSlug,
                    'title'       => $group->title,
                    'order'       => $group->order,
                    'description' => $group->description,
                    'icon'        => $group->icon,
                    'category'    => $group->taskCategory,
                    'pages'       => $this->pages($section, $groupSlug, $group->taskCategory, $pages, $problems, $covers, $help, $start),
                ];
            }

            $problems = [...$problems, ...$this->duplicateOrders($section, $groups)];
            usort($groups, static fn(array $a, array $b): int => $a['order'] <=> $b['order']);
            $menu[$section] = $groups;
        }

        $problems = [...$problems, ...self::movedProblems($menu)];

        $seen = [];
        foreach ($start as $file => $place) {
            if (isset($seen[$place])) {
                $problems[] = sprintf('%s has start %d, which %s already has', $file, $place, $seen[$place]);
            }
            $seen[$place] = $file;
        }
        asort($start);

        return ['menu' => $menu, 'problems' => $problems, 'covers' => $covers, 'help' => $help, 'start' => $start, 'groups' => $details];
    }

    /**
     * The Markdown of a content file without its header, and without what it says about the
     * package repository until that is live.
     */
    public function body(string $file): string
    {
        $body = $this->source($file);
        if (!str_contains($body, RepositoryText::OPEN)) {
            return $body;
        }

        return RepositoryText::apply($body, $this->repositoryLive ?? Releases::repositoryIsLive($this->contentDir));
    }

    /**
     * The Markdown of a content file without its header, with every mark in it.
     */
    public function source(string $file): string
    {
        $source = $this->read($file);
        if ($source === '') {
            return '';
        }
        try {
            return $this->frontMatter->parse($source)->getContent();
        } catch (InvalidFrontMatterException) {
            return $source;
        }
    }

    /**
     * The line of a content file its body starts on, counting the header's lines, so a problem
     * found in the body names the line an editor shows.
     */
    public function bodyLine(string $file): int
    {
        return substr_count($this->read($file), "\n") - substr_count($this->body($file), "\n") + 1;
    }

    /**
     * @param string $category The task category the group holds, or empty for any other group.
     * @param list<string> $files
     * @param list<string> $problems
     * @param array<string, list<string>> $covers Each page's covers header, by its file.
     * @param array<string, list<string>> $help Each page's help header, by its file, for a page that has one.
     * @param array<string, int> $start Each page's start header, by its file, for a page that has one.
     * @return list<array{slug: string, title: string, description: string, order: int, steps: bool, where: list<string>, file: string, task: string, parent: string, facts: array<string, string>, minutes: int}>
     */
    private function pages(string $section, string $groupSlug, string $category, array $files, array &$problems, array &$covers, array &$help, array &$start): array
    {
        $pages = [];
        foreach ($files as $name) {
            $file = $section . '/' . $groupSlug . '/' . $name;
            $slug = substr($name, 0, -3);
            if (preg_match(self::SLUG, $slug) !== 1) {
                $problems[] = $file . ' has a file name that is not lowercase words joined by hyphens';
                continue;
            }

            $header = $this->header($file, PageHeader::PAGE_KEYS, $problems);
            if ($header === null) {
                continue;
            }

            $covers[$file] = $header->covers;
            if ($header->help !== []) {
                $help[$file] = $header->help;
            }
            if ($header->start !== null) {
                $start[$file] = $header->start;
            }
            $pages[]       = [
                'slug'        => $slug,
                'title'       => $header->title,
                'description' => $header->description,
                'order'       => $header->order,
                'steps'       => $header->steps,
                'where'       => $header->where,
                'file'        => $file,
                'task'        => TaskPages::claimedTask($category, $header->covers) ?? '',
                'parent'      => $header->parent,
                'facts'       => $header->facts !== [] ? $header->facts : self::settingsFact($header->covers),
                'buttons'     => $header->buttons,
                'minutes'     => RenderedPage::minutesFor(str_word_count($this->body($file))),
                ...($header->movedFrom !== [] ? ['moved_from' => $header->movedFrom] : []),
            ];
        }

        $seen = [];
        foreach ($pages as $page) {
            if (isset($seen[$page['order']])) {
                $problems[] = sprintf('%s has order %d, which %s already has', $page['file'], $page['order'], $seen[$page['order']]);
            }
            $seen[$page['order']] = $page['file'];
        }
        usort($pages, static fn(array $a, array $b): int => $a['order'] <=> $b['order']);

        return $this->nested($pages, $problems);
    }

    /**
     * A problem for each old address a page names that a page or a group has now, which would
     * never send anyone on, and for each that another page names too, which could send a person
     * to only one of them.
     *
     * @param MenuArray $menu
     * @return list<string>
     */
    private static function movedProblems(array $menu): array
    {
        $current = [];
        foreach ($menu as $section => $groups) {
            foreach ($groups as $group) {
                $current['/' . $section . '/' . $group['slug']] = $section . '/' . $group['slug'] . '/' . self::GROUP_FILE;
                foreach ($group['pages'] as $page) {
                    $current['/' . $section . '/' . $group['slug'] . '/' . $page['slug']] = $page['file'];
                }
            }
        }

        $problems = [];
        $claimed  = [];
        foreach ($menu as $groups) {
            foreach ($groups as $group) {
                foreach ($group['pages'] as $page) {
                    foreach ($page['moved_from'] ?? [] as $address) {
                        if (isset($current[$address])) {
                            $problems[] = sprintf('%s was moved from %s, which is the address of %s now', $page['file'], $address, $current[$address]);
                        } elseif (isset($claimed[$address])) {
                            $problems[] = sprintf('%s was moved from %s, which %s was moved from too', $page['file'], $address, $claimed[$address]);
                        } else {
                            $claimed[$address] = $page['file'];
                        }
                    }
                }
            }
        }

        return $problems;
    }

    /**
     * What a page that documents settings shows in a list of pages: how many it documents.
     *
     * @param list<string> $covers
     * @return array<string, string>
     */
    private static function settingsFact(array $covers): array
    {
        $count = count(array_filter($covers, static fn(string $entry): bool => str_starts_with($entry, 'setting:')));

        return $count === 0 ? [] : ['Documents' => $count === 1 ? '1 setting' : $count . ' settings'];
    }

    /**
     * The pages in reading order, each followed by the pages under it, and a problem for a
     * parent that is no other page of the group or has a parent of its own.
     *
     * @template T of array{slug: string, file: string, parent: string}
     * @param list<T> $pages
     * @param list<string> $problems
     * @return list<T>
     */
    private function nested(array $pages, array &$problems): array
    {
        $parents = array_column($pages, 'parent', 'slug');
        $nested  = [];
        foreach ($pages as $page) {
            $parent = $page['parent'];
            if ($parent === '') {
                $nested[] = $page;
                foreach ($pages as $child) {
                    if ($child['parent'] === $page['slug'] && $child['slug'] !== $page['slug']) {
                        $nested[] = $child;
                    }
                }
            } elseif ($parent === $page['slug'] || !isset($parents[$parent])) {
                $problems[] = $page['file'] . ' names the parent ' . $parent . ', and its group has no other page of that name';
            } elseif ($parents[$parent] !== '') {
                $problems[] = $page['file'] . ' names the parent ' . $parent . ', which has a parent of its own, and the menu holds two levels';
            }
        }

        return $nested;
    }

    /**
     * @param list<array{slug: string, title: string, order: int, pages: list<mixed>}> $groups
     * @return list<string>
     */
    private function duplicateOrders(string $section, array $groups): array
    {
        $problems = [];
        $seen     = [];
        foreach ($groups as $group) {
            if (isset($seen[$group['order']])) {
                $problems[] = sprintf(
                    '%s/%s/%s has order %d, which the group %s already has',
                    $section,
                    $group['slug'],
                    self::GROUP_FILE,
                    $group['order'],
                    $seen[$group['order']],
                );
            }
            $seen[$group['order']] = $group['slug'];
        }

        return $problems;
    }

    /**
     * @param array<string, bool> $keys
     * @param list<string> $problems
     */
    private function header(string $file, array $keys, array &$problems): ?PageHeader
    {
        try {
            $data = $this->frontMatter->parse($this->read($file))->getFrontMatter();
        } catch (InvalidFrontMatterException $e) {
            $problems[] = $file . ' has a header that is not valid YAML: ' . $e->getMessage();

            return null;
        }

        $header = PageHeader::from($data, $keys);
        if (is_array($header)) {
            foreach ($header as $problem) {
                $problems[] = $file . ' ' . $problem;
            }

            return null;
        }

        return $header;
    }

    /**
     * A file's source. A group the API description makes has no file, and reads as empty.
     */
    private function read(string $file): string
    {
        $path   = $this->contentDir . '/' . $file;
        $source = is_file($path) ? file_get_contents($path) : false;

        return $source === false ? '' : $source;
    }

    /**
     * @return list<string>
     */
    private function folders(string $dir): array
    {
        $names = is_dir($dir) ? scandir($dir) : false;
        if ($names === false) {
            return [];
        }

        return array_values(array_filter(
            $names,
            static fn(string $name): bool => $name[0] !== '.' && is_dir($dir . '/' . $name),
        ));
    }

    /**
     * The page files of a group folder, `_group.md` left out.
     *
     * @return list<string>
     */
    private function markdownFiles(string $groupDir): array
    {
        $names = scandir($this->contentDir . '/' . $groupDir);
        if ($names === false) {
            return [];
        }

        return array_values(array_filter(
            $names,
            static fn(string $name): bool => str_ends_with($name, '.md') && $name !== self::GROUP_FILE,
        ));
    }
}
