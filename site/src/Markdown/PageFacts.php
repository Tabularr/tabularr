<?php

declare(strict_types=1);

namespace Site\Markdown;

use Site\Content\TaskCatalog;
use Site\Markdown\Node\PageList;
use Site\Markdown\Ports\AppReferences;
use Site\Markdown\Ports\PageLinks;
use Site\Menu\MenuPage;

/**
 * Builds the list of pages a group's page and a parent page show, with what a reader weighs at
 * a glance beside each one.
 *
 * A task's item shows its icon and Run Task's labels, and its facts are the tools and the
 * connection it needs. An API operation's facts are its method, and any other page's its
 * `facts` header, then the places it covers and its reading time. A list that mixes them holds
 * the other pages first, then the tasks Run Task lists, then the ones it does not.
 *
 * @phpstan-import-type PageListGroup from PageList
 * @phpstan-import-type PageListItem from PageList
 * @phpstan-import-type PageListLabel from PageList
 */
final readonly class PageFacts
{
    /** Each run of a mixed list, with its heading and the line under it. */
    private const array RUNS = [
        'pages'  => ['Overviews', ''],
        'picker' => ['Listed in Run Task', ''],
        'other'  => ['Not listed in Run Task', 'These tasks start from a schedule, from their own dialog, or from the place in Tabularr that needs them. Each page says which.'],
    ];

    private const string CHANGES_FILES = 'Changes files';

    private const string WRITES_NEW = 'Writes new files';

    private const string CHANGES_NOTHING = 'Changes no file';

    /** Each result as the count of several tasks reads it, such as "17 change files". */
    private const array PLURAL = [
        self::CHANGES_FILES   => 'change files',
        self::WRITES_NEW      => 'write new files',
        self::CHANGES_NOTHING => 'change no file',
    ];

    public function __construct(
        private ?TaskCatalog $tasks,
    ) {}

    /**
     * @param list<MenuPage> $pages
     */
    public function pageList(array $pages, PageLinks $links, AppReferences $references): PageList
    {
        $runs = array_fill_keys(array_keys(self::RUNS), []);
        foreach ($pages as $page) {
            $task = $this->task($page);
            $run  = match (true) {
                $task === null                                 => 'pages',
                (self::map($task['launch'] ?? null)['picker'] ?? false) === true => 'picker',
                default                                        => 'other',
            };
            $runs[$run][] = $this->item($page, $task, $links, $references);
        }

        $runs   = array_filter($runs, static fn(array $items): bool => $items !== []);
        $headed = count($runs) > 1;
        $groups = [];
        foreach ($runs as $run => $items) {
            $groups[] = [
                'title' => $headed ? self::RUNS[$run][0] : '',
                'note'  => $headed ? self::RUNS[$run][1] : '',
                'items' => $items,
            ];
        }

        return new PageList($this->summary($pages), $groups);
    }

    /**
     * @param array<string, mixed>|null $task
     * @return PageListItem
     */
    private function item(MenuPage $page, ?array $task, PageLinks $links, AppReferences $references): array
    {
        return [
            'title'       => $page->title,
            'href'        => $links->page($page, ''),
            'description' => NavigationPaths::held($page->description),
            'icon'        => $task === null ? '' : ($references->icon('task', $page->task) ?? ''),
            'labels'      => $task === null ? [] : self::labels($task),
            'facts'       => $task === null ? $this->facts($page) : self::taskFacts($task),
        ];
    }

    /**
     * @return list<array{label: string, value: string}>
     */
    private function facts(MenuPage $page): array
    {
        if ($page->method !== '') {
            return [['label' => 'Method', 'value' => $page->method]];
        }

        $facts = [];
        foreach ($page->facts as $label => $value) {
            $facts[] = ['label' => $label, 'value' => $value];
        }
        if ($facts !== []) {
            return $facts;
        }

        if ($page->where !== []) {
            $facts[] = ['label' => 'In Tabularr', 'value' => NavigationPaths::held(implode(', ', $page->where))];
        }
        $facts[] = ['label' => 'Reading', 'value' => $page->minutes === 1 ? '1 minute' : $page->minutes . ' minutes'];

        return $facts;
    }

    /**
     * The labels Run Task shows on the task's tile, in its order.
     *
     * @param array<string, mixed> $task
     * @return list<PageListLabel>
     */
    private static function labels(array $task): array
    {
        $labels = [];
        foreach (is_array($task['labels'] ?? null) ? $task['labels'] : [] as $label) {
            $label = self::map($label);
            $text  = $label['text'] ?? '';
            if (is_string($text) && $text !== '') {
                $tone     = $label['tone'] ?? '';
                $title    = $label['title'] ?? '';
                $labels[] = ['text' => $text, 'tone' => is_string($tone) ? $tone : '', 'title' => is_string($title) ? $title : ''];
            }
        }

        return $labels;
    }

    /**
     * The tools every file needs and the connection the task needs, such as "Radarr or Sonarr".
     *
     * @param array<string, mixed> $task
     * @return list<array{label: string, value: string}>
     */
    private static function taskFacts(array $task): array
    {
        $needs = self::map($task['needs'] ?? null);
        $tools = [];
        foreach (is_array($needs['required_tools'] ?? null) ? $needs['required_tools'] : [] as $tool) {
            $name = self::map($tool)['name'] ?? '';
            if (is_string($name) && $name !== '') {
                $tools[] = $name;
            }
        }
        $facts = $tools === [] ? [] : [['label' => 'Needs', 'value' => implode(', ', $tools)]];

        foreach (is_array($needs['required_connections'] ?? null) ? $needs['required_connections'] : [] as $services) {
            $names = array_values(array_filter(is_array($services) ? $services : [], is_string(...)));
            if ($names !== []) {
                $last    = array_pop($names);
                $facts[] = ['label' => 'Connection', 'value' => $names === [] ? $last : implode(', ', $names) . (count($names) > 1 ? ',' : '') . ' or ' . $last];
            }
        }

        return $facts;
    }

    /**
     * What a task does to files, as the count of a list reads it.
     *
     * @param array<string, mixed> $task
     */
    private static function change(array $task): string
    {
        $changes = self::map($task['changes'] ?? null);

        return match (true) {
            ($changes['writes_files'] ?? false) !== true  => self::CHANGES_NOTHING,
            ($task['scope'] ?? '') === 'system'           => self::CHANGES_FILES,
            ($changes['mutates_files'] ?? false) !== true => self::WRITES_NEW,
            default                                       => self::CHANGES_FILES,
        };
    }

    /**
     * Counts a list of task pages by what they do to files. Any other list needs no count.
     *
     * @param list<MenuPage> $pages
     */
    private function summary(array $pages): string
    {
        $counts = [self::CHANGES_FILES => 0, self::WRITES_NEW => 0, self::CHANGES_NOTHING => 0];
        $tasks  = 0;
        foreach ($pages as $page) {
            $task = $this->task($page);
            if ($task !== null) {
                $counts[self::change($task)]++;
                $tasks++;
            }
        }
        if ($tasks === 0) {
            return '';
        }

        $parts = [];
        foreach ($counts as $label => $count) {
            if ($count > 0) {
                $parts[] = $count . ' ' . ($count === 1 ? strtolower($label) : self::PLURAL[$label]);
            }
        }
        $last = array_pop($parts);
        $list = match (count($parts)) {
            0       => (string) $last,
            1       => $parts[0] . ' and ' . $last,
            default => implode(', ', $parts) . ', and ' . $last,
        };

        return ($tasks === 1 ? '1 task' : $tasks . ' tasks') . ': ' . $list . '.';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function task(MenuPage $page): ?array
    {
        return $page->task === '' ? null : $this->tasks?->task($page->task);
    }

    /**
     * @return array<mixed>
     */
    private static function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }
}
