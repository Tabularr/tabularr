<?php

declare(strict_types=1);

namespace Site\Content;

use Site\Menu\Menu;

/**
 * The front matter header of a page or a group, validated against the keys of its kind.
 */
final readonly class PageHeader
{
    /** @var array<string, bool> A page's keys, each with whether it is required. */
    public const array PAGE_KEYS = [
        'title'       => true,
        'description' => true,
        'order'       => true,
        'steps'       => false,
        'where'       => false,
        'covers'      => false,
        'help'        => false,
        'start'       => false,
        'parent'      => false,
        'facts'       => false,
        'buttons'     => false,
        'moved_from'  => false,
    ];

    /** @var array<string, bool> A group's keys in `_group.md`, each with whether it is required. */
    public const array GROUP_KEYS = [
        'title'       => true,
        'order'       => true,
        'description' => false,
        'icon'        => false,
        'category'    => false,
    ];

    /** A task group's category: the one word a task declares, such as `subtitles`. */
    public const string CATEGORY = '/^[a-z]+$/';

    /** A group's icon: the value of an `App\Web\Config\Icon` case, such as `libraries-page`. */
    public const string ICON = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    /**
     * An address a page had before it moved: a section, a group, and a page's file name, or a
     * section and a group for a group's own page, such as `/manual/rename-tasks/shorten-long-filenames`.
     * {@see isOldAddress()} also asks that the section is one of `Menu::SECTIONS`.
     */
    public const string MOVED_FROM = '~^(?:/[a-z0-9]+(?:-[a-z0-9]+)*){2,3}$~';

    /**
     * @param list<string> $where
     * @param list<string> $covers The paths and ids the page covers, as `Covers` reads them.
     * @param list<string> $help The topics whose help button and F1 key open the page, such as `dialog:library-path#add-its-folders`.
     * @param int|null $start The page's place in the app's Start here list, or null when it has none.
     * @param string $icon A group's icon, which `ICON` shapes, or empty.
     * @param string $parent The slug of the page in the same group this page sits under in the menu, or empty.
     * @param array<string, string> $facts What a list of pages shows beside this page, each label with its value.
     * @param string $taskCategory The task category a group holds, which `CATEGORY` shapes, or empty.
     * @param list<string> $buttons The names the app gives a button and another control that the page means as the button.
     * @param list<string> $movedFrom The addresses the page had before it moved, which `MOVED_FROM` shapes and the site sends to its address.
     */
    public function __construct(
        public string $title,
        public string $description,
        public int $order,
        public bool $steps,
        public array $where,
        public array $covers = [],
        public array $help = [],
        public ?int $start = null,
        public string $icon = '',
        public string $parent = '',
        public array $facts = [],
        public string $taskCategory = '',
        public array $buttons = [],
        public array $movedFrom = [],
    ) {}

    /**
     * Validates a parsed header. Returns the header, or the list of what is wrong with it.
     *
     * @param array<string, bool> $keys PAGE_KEYS or GROUP_KEYS
     * @return self|list<string>
     */
    public static function from(mixed $data, array $keys): self|array
    {
        if (!is_array($data)) {
            return ['has no front matter header'];
        }

        $problems = [];
        foreach ($data as $key => $_) {
            if (!is_string($key) || !isset($keys[$key])) {
                $problems[] = sprintf('has the unknown header key "%s"', $key);
            }
        }

        foreach ($keys as $key => $required) {
            if ($required && !array_key_exists($key, $data)) {
                $problems[] = sprintf('is missing the header key "%s"', $key);
            }
        }

        $title       = $data['title'] ?? '';
        $description = $data['description'] ?? '';
        $order       = $data['order'] ?? 0;
        $steps       = $data['steps'] ?? false;
        $where       = $data['where'] ?? [];
        $where       = is_string($where) ? [$where] : $where;
        $covers      = $data['covers'] ?? [];
        $covers      = is_string($covers) ? [$covers] : $covers;
        $help        = $data['help'] ?? [];
        $help        = is_string($help) ? [$help] : $help;
        $start       = $data['start'] ?? null;
        $icon        = $data['icon'] ?? '';
        $parent      = $data['parent'] ?? '';
        $facts       = $data['facts'] ?? [];
        $category    = $data['category'] ?? '';
        $buttons     = $data['buttons'] ?? [];
        $buttons     = is_string($buttons) ? [$buttons] : $buttons;
        $movedFrom   = $data['moved_from'] ?? [];
        $movedFrom   = is_string($movedFrom) ? [$movedFrom] : $movedFrom;

        if (!is_string($title) || (isset($data['title']) && trim($title) === '')) {
            $problems[] = 'has a title that is not text';
        }
        if (!is_string($description) || (isset($data['description']) && trim($description) === '')) {
            $problems[] = 'has a description that is not text';
        }
        if (!is_int($order)) {
            $problems[] = 'has an order that is not an integer';
        }
        if (!is_bool($steps)) {
            $problems[] = 'has a steps value that is not true or false';
        }
        if (!is_array($where) || !array_is_list($where) || array_filter($where, is_string(...)) !== $where) {
            $problems[] = 'has a where value that is not text or a list of text';
        }
        if (!is_array($covers) || !array_is_list($covers) || array_filter($covers, is_string(...)) !== $covers) {
            $problems[] = 'has a covers value that is not text or a list of text';
        }
        if (!is_array($help) || !array_is_list($help) || array_filter($help, is_string(...)) !== $help) {
            $problems[] = 'has a help value that is not text or a list of text';
        }
        if ($start !== null && (!is_int($start) || $start < 1)) {
            $problems[] = 'has a start value that is not a whole number from 1';
        }
        if (!is_string($icon) || (isset($data['icon']) && preg_match(self::ICON, $icon) !== 1)) {
            $problems[] = 'has an icon that is not lowercase words joined by hyphens';
        }

        if (!is_string($parent) || (isset($data['parent']) && preg_match(self::ICON, $parent) !== 1)) {
            $problems[] = 'has a parent that is not a page\'s file name';
        }
        if (!is_string($category) || (isset($data['category']) && preg_match(self::CATEGORY, $category) !== 1)) {
            $problems[] = 'has a category that is not one lowercase word';
        }
        if (!is_array($facts) || ($facts !== [] && array_is_list($facts)) || array_filter($facts, is_string(...)) !== $facts) {
            $problems[] = 'has a facts value that is not labels with text';
        }
        if (!is_array($buttons) || !array_is_list($buttons) || array_filter($buttons, is_string(...)) !== $buttons) {
            $problems[] = 'has a buttons value that is not text or a list of text';
        }
        if (!is_array($movedFrom) || !array_is_list($movedFrom)
            || array_filter($movedFrom, self::isOldAddress(...)) !== $movedFrom) {
            $problems[] = 'has a moved_from value that is not a list of old page addresses, such as /manual/group/page';
        }

        if ($problems !== [] || !is_string($title) || !is_string($description) || !is_int($order)
            || !is_bool($steps) || !is_array($where) || !is_array($covers) || !is_array($help)
            || !(is_int($start) || $start === null) || !is_string($icon) || !is_string($parent) || !is_array($facts) || !is_string($category) || !is_array($buttons) || !is_array($movedFrom)) {
            return $problems;
        }

        /**
         * @var list<string> $where
         * @var list<string> $covers
         * @var list<string> $help
         * @var array<string, string> $facts
         * @var list<string> $buttons
         * @var list<string> $movedFrom
         */
        return new self(trim($title), trim($description), $order, $steps, $where, $covers, $help, $start, $icon, $parent, $facts, $category, $buttons, $movedFrom);
    }

    /**
     * Whether a `moved_from` entry is an address the site could have answered with a page, so
     * the front controller reaches it: `MOVED_FROM`'s shape in a section the menu has.
     */
    private static function isOldAddress(mixed $address): bool
    {
        return is_string($address)
            && preg_match(self::MOVED_FROM, $address) === 1
            && isset(Menu::SECTIONS[explode('/', $address)[1]]);
    }
}
