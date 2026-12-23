<?php

declare(strict_types=1);

namespace Site\Content;

use Site\Markdown\HeadingIds;

/**
 * Holds the manual's task groups to one page per built-in task, each in the shape a task page
 * has.
 *
 * A task group is a manual group whose `_group.md` names a `category`, and each category the
 * tasks declare has one, titled and drawn as Run Task's sidebar draws it. A page claims a task
 * by a `task:<key>` entry in its header's `covers`. A page in a task group that claims none is
 * a lead page, which explains what a family of tasks shares, and its shape is free. A claimed task's page has the nine sections of `SECTIONS` in order, each holding
 * text, with the generated block its section needs at its top, and an `### Undo` part in How
 * it works that names the places a change can be taken back from. It claims `task:<key>` in its
 * `help` header too, and no other page does, so the app's links to the task open it.
 */
final readonly class TaskPages
{
    /** The icon of a category's group is this prefix and the category, as Run Task draws it. */
    public const string ICON_PREFIX = 'task-category-';

    /** Each `##` heading of a task page in order, with the block its section opens with. */
    public const array SECTIONS = [
        'When to use it'      => null,
        'What it does'        => null,
        'How it works'        => 'summary',
        'What it needs'       => 'needs',
        'Options'             => 'options',
        'What it skips'       => 'skips',
        'What overrides it'   => 'overrides',
        'Pitfalls and quirks' => null,
        'Examples'            => null,
    ];

    /** The sections of a task page whose naming of a tool its needs list must match. */
    private const array TOOL_SECTIONS = ['How it works', 'What it needs'];

    /** The help topic kind a task page claims, followed by its task's key. */
    private const string TOPIC = 'task:';

    /** The `###` heading in How it works that says how a run's changes are taken back. */
    public const string UNDO = 'Undo';

    /** The pages an Undo part links to, by the change that makes it name each one. */
    private const array UNDO_PAGES = [
        'stages_output' => ['staged-files'],
        'writes_files'  => ['trash', 'file-history'],
    ];

    public function __construct(
        private string $contentDir,
        private TaskCatalog $catalog,
    ) {}

    /**
     * Every problem with the task groups, where every built-in task has its page.
     *
     * @return list<string>
     */
    public function check(): array
    {
        $scanner  = new ContentScanner($this->contentDir);
        $scan     = $scanner->scan();
        $groups   = self::taskGroups($scan['groups']);
        $problems = $this->groupProblems($scan['menu']['manual'] ?? []);
        $claimed  = [];
        foreach ($scan['covers'] as $file => $covers) {
            $group = self::groupOf($file);
            if (!isset($groups[$group])) {
                continue;
            }
            $keys = self::claims($covers);
            if (count($keys) > 1) {
                $problems[] = sprintf('%s claims %d tasks, and a task page claims one', $file, count($keys));
                continue;
            }
            if ($keys === []) {
                continue;
            }
            $key  = $keys[0];
            $task = $this->catalog->task($key);
            if ($task === null) {
                $problems[] = sprintf('%s claims task:%s, which no built-in task has', $file, $key);
                continue;
            }
            if (isset($claimed[$key])) {
                $problems[] = sprintf('%s claims task:%s, which %s already claims', $file, $key, $claimed[$key]);
                continue;
            }
            $claimed[$key] = $file;
            $category      = is_string($task['category'] ?? null) ? $task['category'] : '';
            if ($category !== $groups[$group]) {
                $problems[] = sprintf('%s claims a task of the category %s, which the group %s does not hold', $file, $category, $group);
            }
            if (!in_array(self::TOPIC . $key, self::topics($scan['help'][$file] ?? []), true)) {
                $problems[] = sprintf('%s does not claim the help topic %s%s, which Tabularr links its task to', $file, self::TOPIC, $key);
            }
            $problems = [...$problems, ...$this->shape($file, $scanner->body($file), $key, $task)];
        }
        foreach ($scan['help'] as $file => $entries) {
            foreach (self::topics($entries) as $topic) {
                $key = substr($topic, strlen(self::TOPIC));
                if (in_array($key, self::claims($scan['covers'][$file] ?? []), true)) {
                    continue;
                }
                if (str_starts_with($topic, self::TOPIC) && isset($claimed[$key])) {
                    $problems[] = sprintf('%s claims the help topic %s, and %s is the page of that task', $file, $topic, $claimed[$key]);
                }
                if (str_starts_with($topic, self::TOPIC) && !isset($claimed[$key])) {
                    $problems[] = sprintf('%s claims the help topic %s, and no page in a task group claims that task', $file, $topic);
                }
            }
        }

        foreach ($this->catalog->keys() as $key) {
            if (!isset($claimed[$key])) {
                $problems[] = sprintf('task:%s has no page in a task group', $key);
            }
        }

        return $problems;
    }

    /**
     * The problems with the task groups themselves: a category the tasks declare with no group or
     * with two, a category no task declares, a title or an icon Run Task does not give it, and
     * groups out of Run Task's order or split by another group.
     *
     * @param list<array{slug: string, title: string, order: int, icon?: string, category?: string}> $menu The manual's groups in menu order.
     * @return list<string>
     */
    private function groupProblems(array $menu): array
    {
        $categories = $this->catalog->categories();
        $problems   = [];
        $seen       = [];
        $positions  = [];
        foreach ($menu as $position => $group) {
            $category = $group['category'] ?? '';
            if ($category === '') {
                continue;
            }
            $positions[] = $position;
            $file        = 'manual/' . $group['slug'] . '/' . ContentScanner::GROUP_FILE;
            if (isset($seen[$category])) {
                $problems[] = sprintf('%s holds the category %s, which manual/%s already holds', $file, $category, $seen[$category]);
            }
            $seen[$category] = $group['slug'];
            if (!in_array($category, $categories, true)) {
                $problems[] = sprintf('%s holds the category %s, which no built-in task declares', $file, $category);
            }
            if ($group['title'] !== self::title($category)) {
                $problems[] = sprintf('%s has the title "%s", and Run Task names the category "%s"', $file, $group['title'], self::title($category));
            }
            if (($group['icon'] ?? '') !== self::ICON_PREFIX . $category) {
                $problems[] = sprintf('%s has the icon "%s", and Run Task draws the category with %s%s', $file, $group['icon'] ?? '', self::ICON_PREFIX, $category);
            }
        }
        foreach (array_diff($categories, array_keys($seen)) as $category) {
            $problems[] = sprintf('The category %s has no task group in the manual', $category);
        }

        $order  = array_map('strval', array_keys($seen));
        $sorted = array_values(array_filter([...$categories, ...array_diff($order, $categories)], static fn(string $category): bool => in_array($category, $order, true)));
        $together = $positions === [] || max($positions) - min($positions) === count($positions) - 1;
        if ($order !== $sorted || !$together) {
            $problems[] = sprintf(
                'The task groups stand together in the order Run Task lists their categories, %s, and the menu has %s',
                implode(', ', $sorted),
                implode(', ', array_column($menu, 'slug')),
            );
        }

        return $problems;
    }

    /**
     * A category's name as Run Task's sidebar shows it: the word with a capital letter.
     */
    public static function title(string $category): string
    {
        return ucfirst($category);
    }

    /**
     * The problems with one task page's sections.
     *
     * @param array<string, mixed> $task
     * @return list<string>
     */
    private function shape(string $file, string $markdown, string $key, array $task): array
    {
        $sections = self::sections($markdown);
        $expected = array_keys(self::SECTIONS);
        $problems = [];
        if (self::textAboveFirstSection($markdown)) {
            $problems[] = sprintf('%s has text above its first section, and a task page opens with "## %s"', $file, $expected[0]);
        }
        if (array_keys($sections) !== $expected) {
            return [...$problems, sprintf('%s has the sections %s, and a task page has %s', $file, self::quoted(array_keys($sections)), self::quoted($expected))];
        }

        foreach (self::SECTIONS as $heading => $block) {
            $lines = $sections[$heading];
            if ($lines === []) {
                $problems[] = sprintf('%s leaves "%s" empty', $file, $heading);
                continue;
            }
            if ($block !== null && preg_match('/^<!--\s*task:' . $block . '\s+' . preg_quote($key, '/') . '\s*-->$/', $lines[0]) !== 1) {
                $problems[] = sprintf('%s does not open "%s" with <!-- task:%s %s -->', $file, $heading, $block, $key);
            }
        }
        $undo = self::sections($markdown, '### ', 'How it works')[self::UNDO] ?? null;

        return [...$problems, ...$this->undo($file, $undo, $task), ...self::tools($file, $sections, $task)];
    }

    /**
     * The problems with a task page's Undo part.
     *
     * @param list<string>|null $lines
     * @param array<string, mixed> $task
     * @return list<string>
     */
    private function undo(string $file, ?array $lines, array $task): array
    {
        if ($lines === null) {
            return [sprintf('%s has no "### %s" in "How it works"', $file, self::UNDO)];
        }
        if ($lines === []) {
            return [sprintf('%s leaves "### %s" empty', $file, self::UNDO)];
        }

        preg_match_all('/\]\(([^)\s#]+)/', implode("\n", $lines), $matches);
        $linked   = array_map(static fn(string $target): string => basename($target, '.md'), $matches[1]);
        $changes  = is_array($task['changes'] ?? null) ? $task['changes'] : [];
        $problems = [];
        foreach (self::UNDO_PAGES as $change => $pages) {
            if (($changes[$change] ?? false) !== true) {
                continue;
            }
            foreach (array_diff($pages, $linked) as $page) {
                $problems[] = sprintf('%s does not link to %s in "### %s", and the task sets %s', $file, $page, self::UNDO, $change);
            }
        }

        return $problems;
    }

    /**
     * The problems of a page that names a tool in How it works or What it needs which its needs
     * list leaves out. The list names the tools every file needs, the tools the task declares
     * for some files, and MediaInfo, which reads each file a run writes or changes. A tool
     * name followed by "cache" names the app's stored readings, not a run of the tool.
     *
     * @param array<string, list<string>> $sections
     * @param array<string, mixed> $task
     * @return list<string>
     */
    private static function tools(string $file, array $sections, array $task): array
    {
        $text = '';
        foreach (self::TOOL_SECTIONS as $heading) {
            $fence = false;
            foreach ($sections[$heading] ?? [] as $line) {
                if (preg_match('/^(`{3,}|~{3,})/', $line) === 1) {
                    $fence = !$fence;
                } elseif (!$fence) {
                    $text .= $line . "\n";
                }
            }
        }

        $named = [];
        if (preg_match_all('/\{setting:tools\.(\w+)_path\}/', $text, $settings) > 0) {
            $named = $settings[1];
        }
        if (preg_match_all('/\b(mkvmerge|mkvextract|mkvpropedit|ffmpeg|ffprobe)\b(?! cache)/i', $text, $words) > 0) {
            $named = [...$named, ...array_map(strtolower(...), $words[1])];
        }
        if (str_contains($text, 'MediaInfo program')) {
            $named[] = 'mediainfo';
        }

        $missing = array_diff(array_unique($named), self::declaredTools($task));
        sort($missing);

        return array_map(
            static fn(string $tool): string => sprintf('%s names %s in "How it works" or "What it needs", and the task declares no use of it, so its needs list leaves it out', $file, $tool),
            $missing,
        );
    }

    /**
     * The tools a task page's needs list names, by their executable names.
     *
     * @param array<string, mixed> $task
     * @return list<string>
     */
    private static function declaredTools(array $task): array
    {
        $needs = is_array($task['needs'] ?? null) ? $task['needs'] : [];
        $tools = is_array($needs['required_tools'] ?? null) ? $needs['required_tools'] : [];
        foreach (is_array($needs['tools_for'] ?? null) ? $needs['tools_for'] : [] as $use) {
            $tools = [...$tools, ...(is_array($use) && is_array($use['tools'] ?? null) ? $use['tools'] : [])];
        }

        $names = [];
        foreach ($tools as $tool) {
            if (is_array($tool) && is_string($tool['setting'] ?? null) && preg_match('/^tools\.(\w+)_path$/', $tool['setting'], $match) === 1) {
                $names[] = $match[1];
            }
        }
        $changes = is_array($task['changes'] ?? null) ? $task['changes'] : [];
        if (($task['scope'] ?? '') !== 'system' && ($changes['writes_files'] ?? false) === true) {
            $names[] = 'mediainfo';
        }

        return $names;
    }

    /**
     * The key of the one task a page claims, or null for a lead page, a page outside the task
     * groups, or a page that claims several.
     *
     * @param string $category The category of the page's group, or empty for any other group.
     * @param list<string> $covers
     */
    public static function claimedTask(string $category, array $covers): ?string
    {
        $keys = self::claims($covers);

        return $category !== '' && count($keys) === 1 ? $keys[0] : null;
    }

    /**
     * Each manual task group's category, by its folder.
     *
     * @param array<string, array{description: string, icon: string, category: string}> $groups The scan's groups, by section and folder.
     * @return array<string, string>
     */
    private static function taskGroups(array $groups): array
    {
        $categories = [];
        foreach ($groups as $key => $group) {
            $parts = explode('/', $key, 2);
            if ($parts[0] === 'manual' && isset($parts[1]) && $group['category'] !== '') {
                $categories[$parts[1]] = $group['category'];
            }
        }

        return $categories;
    }

    /** The manual group folder a page sits in, or empty for a page outside the manual. */
    private static function groupOf(string $file): string
    {
        $parts = explode('/', $file);

        return count($parts) === 3 && $parts[0] === 'manual' ? $parts[1] : '';
    }

    /**
     * The topics of a help header without their anchors.
     *
     * @param list<string> $entries
     * @return list<string>
     */
    private static function topics(array $entries): array
    {
        return array_map(static fn(string $entry): string => explode('#', $entry, 2)[0], $entries);
    }

    /**
     * The task keys a covers header claims.
     *
     * @param list<string> $covers
     * @return list<string>
     */
    private static function claims(array $covers): array
    {
        $keys = [];
        foreach ($covers as $entry) {
            if (str_starts_with($entry, 'task:')) {
                $keys[] = substr($entry, 5);
            }
        }

        return $keys;
    }

    /**
     * The non-blank lines under each heading of one level, outside fenced code, by heading.
     *
     * With `$within`, only the lines of that `##` section are read.
     *
     * @return array<string, list<string>>
     */
    private static function sections(string $markdown, string $marker = '## ', ?string $within = null): array
    {
        if ($within !== null) {
            $markdown = implode("\n", self::sections($markdown)[$within] ?? []);
        }

        $sections = [];
        $current  = null;
        $fence    = null;
        foreach (preg_split('/\R/', $markdown) ?: [] as $line) {
            $trimmed = trim($line);
            if ($fence === null && preg_match('/^(`{3,}|~{3,})/', $trimmed, $open) === 1) {
                $fence = $open[1];
            } elseif ($fence !== null && str_starts_with($trimmed, $fence)) {
                $fence = null;
                if ($current !== null) {
                    $sections[$current][] = $trimmed;
                }
                continue;
            }
            if ($fence === null && str_starts_with($line, $marker)) {
                $current            = trim(substr($line, strlen($marker)));
                $sections[$current] = [];
                continue;
            }
            // An earlier name stands right under its heading and draws nothing, so the section opens after it.
            if ($current !== null && $trimmed !== '' && ($fence !== null || preg_match(HeadingIds::EARLIER_NAME, $trimmed) !== 1)) {
                $sections[$current][] = $trimmed;
            }
        }

        return $sections;
    }

    /**
     * Whether a page holds text before its first `##` heading. A task page opens with When to use
     * it, so the situation that calls for the task stands in a section a link can open, rather
     * than in a paragraph above the sections.
     */
    private static function textAboveFirstSection(string $markdown): bool
    {
        foreach (preg_split('/\R/', $markdown) ?: [] as $line) {
            if (str_starts_with($line, '## ')) {
                return false;
            }
            if (trim($line) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $headings
     */
    private static function quoted(array $headings): string
    {
        return $headings === [] ? 'none' : '"' . implode('", "', $headings) . '"';
    }
}
