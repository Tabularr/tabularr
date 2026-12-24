<?php

declare(strict_types=1);

namespace Site\Content;

/**
 * The app's names a page references by id, read from `site/data/app-names.json`.
 *
 * `tools/export-site-names.php` writes the file from the app, and `SiteAppNamesTest` fails
 * when it is stale. An id is `kind:key`, such as `setting:library_read_only`. The file also
 * holds the icon of each page and task, each `Icon` case's glyph, and the names the app draws
 * as a button or a menu item.
 *
 * @phpstan-type NamesArray array<string, array<string, array<string, string>>>
 */
final readonly class AppNames
{
    public const string FILE = 'data/app-names.json';

    /** Each kind of id, with its list in the file. */
    public const array KINDS = [
        'setting' => 'settings',
        'task'    => 'tasks',
        'page'    => 'pages',
    ];

    /** The pages a page's `help` header may name, which are the pages whose header draws a help button. */
    public const string HELP_PAGES = 'help_pages';

    /** The dialogs a page's `help` header may name, with their titles, beside the three kinds of id. */
    public const string DIALOGS = 'dialogs';

    /** The subjects a page's `help` header may name, the parts of a screen that are neither a page nor a dialog. */
    public const string SUBJECTS = 'subjects';

    /** Each solid `Icon` case of the app with its glyph, such as `connections-page` and `fa-plug`. */
    public const string ICONS = 'icons';

    /** The names the app draws as a button. */
    public const string BUTTONS = 'buttons';

    /** The glyph of each button the app draws as an icon alone, by the name its label or title gives it. */
    public const string BUTTON_ICONS = 'button_icons';

    /** The names the app draws as a menu item, none of them a button. */
    public const string MENU_ITEMS = 'menu_items';

    /**
     * The buttons whose name the app also gives a setting, an option, a heading, or a toggle,
     * and its toggles, which draw as a button only where the page calls them one, in its text or
     * in its `buttons` header.
     */
    public const string EITHER_BUTTONS = 'either_buttons';

    /**
     * The controls a page may mark that the app's code does not hold as a whole string, such as
     * Plex's Refresh Metadata, which `OtherControls` lists.
     */
    public const string OTHER_CONTROLS = 'other_controls';

    /**
     * The names the app builds at run time from parts, which no whole string in its code holds,
     * such as the trigger wizard's Media managers card that `ConnectionRole::pluralLabel()` makes.
     */
    public const string BUILT_NAMES = 'built_names';

    /** A Font Awesome glyph's class, the only text an icon field may hold. */
    public const string GLYPH = '/^fa-[a-z0-9]+(?:-[a-z0-9]+)*$/';

    /**
     * A reference in a page's text, such as `{setting:library_read_only}`.
     *
     * A key holds letters and digits joined by `.`, `_` or `-`. CommonMark reads an
     * underscore or a star at the edge of a word as emphasis, so a key never starts or ends
     * with one.
     */
    public const string REFERENCE = '/\{(setting|task|page):([^{}\s]*)\}/';

    public const string KEY = '/^[A-Za-z0-9]+(?:[._-][A-Za-z0-9]+)*$/';

    /**
     * The names of each list that the app fills in. They are few, so a name a page marks is held
     * against them alone and not against the whole list.
     *
     * @var array<string, list<string>>
     */
    private array $filled;

    /**
     * @param NamesArray $names
     */
    public function __construct(
        private array $names,
    ) {
        $filled = [];
        foreach ($names as $list => $entries) {
            foreach (array_keys($entries) as $name) {
                if (str_contains((string) $name, UiControls::SLOT)) {
                    $filled[$list][] = (string) $name;
                }
            }
        }
        $this->filled = $filled;
    }

    /**
     * Reads the names file. A missing or unreadable file holds no name, and every
     * reference then fails the page check.
     */
    public static function fromFile(string $file): self
    {
        $json = is_file($file) ? file_get_contents($file) : false;

        return self::fromJson($json === false ? '' : $json);
    }

    public static function fromJson(string $json): self
    {
        $data  = json_decode($json, true);
        $names = [];
        foreach ([...array_values(self::KINDS), self::HELP_PAGES, self::DIALOGS, self::SUBJECTS] as $list) {
            $entries = is_array($data) && is_array($data[$list] ?? null) ? $data[$list] : [];
            foreach ($entries as $key => $entry) {
                if (!is_array($entry) || !is_string($entry['label'] ?? null)) {
                    continue;
                }
                $fields = [];
                foreach ($entry as $field => $value) {
                    $fields[(string) $field] = is_string($value) ? $value : '';
                }
                $names[$list][(string) $key] = $fields;
            }
        }

        $icons = is_array($data) && is_array($data[self::ICONS] ?? null) ? $data[self::ICONS] : [];
        foreach ($icons as $case => $glyph) {
            if (is_string($glyph)) {
                $names[self::ICONS][(string) $case] = ['glyph' => $glyph];
            }
        }
        $buttonIcons = is_array($data) && is_array($data[self::BUTTON_ICONS] ?? null) ? $data[self::BUTTON_ICONS] : [];
        foreach ($buttonIcons as $name => $glyph) {
            if (is_string($glyph)) {
                $names[self::BUTTON_ICONS][(string) $name] = ['glyph' => $glyph];
            }
        }
        foreach ([self::BUTTONS, self::MENU_ITEMS, self::EITHER_BUTTONS, self::OTHER_CONTROLS, self::BUILT_NAMES] as $list) {
            $entries = is_array($data) && is_array($data[$list] ?? null) ? $data[$list] : [];
            foreach ($entries as $name) {
                if (is_string($name)) {
                    $names[$list][$name] = ['label' => $name];
                }
            }
        }

        return new self($names);
    }

    /** Whether the app draws the name on a button and gives it to another control too. */
    public function isEitherButton(string $name): bool
    {
        return isset($this->names[self::EITHER_BUTTONS][UiNames::normalize($name)]);
    }

    /**
     * The glyph of a button the app draws as an icon alone, such as `fa-rotate-right` for Retry
     * failed files, or null for any other name.
     */
    public function buttonGlyph(string $name): ?string
    {
        $glyph = $this->names[self::BUTTON_ICONS][UiNames::normalize($name)]['glyph'] ?? null;

        return $glyph !== null && preg_match(self::GLYPH, $glyph) === 1 ? $glyph : null;
    }

    /**
     * The glyph of every button the app draws as an icon alone.
     *
     * @return list<string>
     */
    public function buttonGlyphs(): array
    {
        return array_values(array_unique(array_filter(
            array_map(fn(string $name): ?string => $this->buttonGlyph($name), array_map(strval(...), array_keys($this->names[self::BUTTON_ICONS] ?? []))),
            static fn(?string $glyph): bool => $glyph !== null,
        )));
    }

    /**
     * The name a reference renders, or null when the app has no such id.
     */
    public function label(string $kind, string $key): ?string
    {
        $list = self::KINDS[$kind] ?? null;

        return $list === null ? null : ($this->names[$list][$key]['label'] ?? null);
    }

    /**
     * The glyph the app draws for a page or a task, such as `fa-plug`, or null for a setting.
     */
    public function icon(string $kind, string $key): ?string
    {
        $list  = $kind === 'setting' ? null : (self::KINDS[$kind] ?? null);
        $glyph = $list === null ? null : ($this->names[$list][$key]['icon'] ?? null);

        return $glyph !== null && preg_match(self::GLYPH, $glyph) === 1 ? $glyph : null;
    }

    /**
     * The glyph of every page and task, each once.
     *
     * @return list<string>
     */
    public function referenceGlyphs(): array
    {
        $glyphs = [];
        foreach (['page', 'task'] as $kind) {
            foreach (array_keys($this->names[self::KINDS[$kind]] ?? []) as $key) {
                $glyphs[] = $this->icon($kind, (string) $key);
            }
        }

        return array_values(array_unique(array_filter($glyphs, static fn(?string $glyph): bool => $glyph !== null)));
    }

    /**
     * The glyph of an `Icon` case, such as `fa-plug` for `connections-page`, or null when the
     * app has no such solid icon.
     */
    public function glyph(string $case): ?string
    {
        $glyph = $this->names[self::ICONS][$case]['glyph'] ?? null;

        return $glyph !== null && preg_match(self::GLYPH, $glyph) === 1 ? $glyph : null;
    }

    /**
     * Whether the app draws a `*UI Name*` as a button, as a menu item, or as neither.
     */
    public function uiNameKind(string $name, bool $calledAButton = false): UiNameKind
    {
        $name = UiNames::normalize($name);

        return match (true) {
            $this->holds(self::BUTTONS, $name)    => UiNameKind::Button,
            $calledAButton && $this->holds(self::EITHER_BUTTONS, $name) => UiNameKind::Button,
            $this->holds(self::MENU_ITEMS, $name) => UiNameKind::MenuItem,
            default                               => UiNameKind::Plain,
        };
    }

    /**
     * Each button and menu item whose name the app fills in with a value, such as Install Update's
     * `Update to {}`, which a page writes with a value in the slot.
     *
     * @return list<string>
     */
    public function filledNames(): array
    {
        $filled = [];
        foreach ([self::BUTTONS, self::EITHER_BUTTONS, self::MENU_ITEMS] as $list) {
            foreach (array_keys($this->names[$list] ?? []) as $name) {
                if (str_contains((string) $name, UiControls::SLOT)) {
                    $filled[] = (string) $name;
                }
            }
        }

        return array_values(array_unique($filled));
    }

    /** Whether the list holds the name, or a name the app fills in that it fills. */
    private function holds(string $list, string $name): bool
    {
        if (isset($this->names[$list][$name])) {
            return true;
        }

        return array_any($this->filled[$list] ?? [], static fn(string $filled): bool => UiNames::fills($filled, $name));
    }

    /**
     * The name of a page a `help` topic names, or null when the page has no help of its own.
     */
    public function helpPageLabel(string $id): ?string
    {
        return $this->names[self::HELP_PAGES][$id]['label'] ?? null;
    }

    /**
     * The id of every page whose header draws a help button, such as `Settings.General`.
     *
     * @return list<string>
     */
    public function helpPageIds(): array
    {
        return array_map(strval(...), array_keys($this->names[self::HELP_PAGES] ?? []));
    }

    /**
     * The title of a dialog a `help` topic names, or null when the app has no such dialog.
     */
    public function dialogLabel(string $id): ?string
    {
        return $this->names[self::DIALOGS][$id]['label'] ?? null;
    }

    /**
     * The name of a subject a `help` topic names, or null when the app has no such subject.
     */
    public function subjectLabel(string $id): ?string
    {
        return $this->names[self::SUBJECTS][$id]['label'] ?? null;
    }

    public function has(string $id): bool
    {
        [$kind, $key] = array_pad(explode(':', $id, 2), 2, '');

        return $this->label($kind, $key) !== null;
    }

    /**
     * Every name the file holds, so a page may write one as a UI name.
     *
     * A page's name is its navigation path, so its last part is listed too. The buttons and the
     * menu items count as well, because `UiControls` reads a button that shows an icon alone by
     * the attribute that names it, which the source reader of `UiNames` cannot see when PHP prints
     * into the same tag, as it does for the task log button of Settings → Trash. A name the app
     * fills in, such as `Update to {}`, is left to `filledNames()`, which matches it with a value.
     *
     * @return list<string>
     */
    public function labels(): array
    {
        $labels = [];
        foreach (self::KINDS as $list) {
            foreach ($this->names[$list] ?? [] as $entry) {
                $labels[] = $entry['label'];
                if ($list === 'pages') {
                    $parts    = explode(' → ', $entry['label']);
                    $labels[] = end($parts);
                }
            }
        }
        foreach ([self::BUTTONS, self::MENU_ITEMS, self::EITHER_BUTTONS, self::OTHER_CONTROLS, self::BUILT_NAMES] as $list) {
            foreach (array_keys($this->names[$list] ?? []) as $name) {
                if (!str_contains((string) $name, UiControls::SLOT)) {
                    $labels[] = (string) $name;
                }
            }
        }

        return array_values(array_unique($labels));
    }

    /**
     * The ids added, removed or changed in any field since `$before`.
     *
     * @return list<string>
     */
    public function changedIds(self $before): array
    {
        $changed = [];
        foreach (self::KINDS as $kind => $list) {
            $now  = $this->names[$list] ?? [];
            $then = $before->names[$list] ?? [];
            foreach (array_keys($now + $then) as $key) {
                if (($now[$key] ?? null) !== ($then[$key] ?? null)) {
                    $changed[] = $kind . ':' . $key;
                }
            }
        }
        sort($changed);

        return $changed;
    }

    /**
     * @return NamesArray
     */
    public function toArray(): array
    {
        return $this->names;
    }
}
