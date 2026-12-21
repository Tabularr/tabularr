<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\SettingsRegistry;
use App\Core\AppVersion;
use App\Core\Process\ExternalTool;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Web\Config\AppDestination;
use App\Web\Config\CommandKey;
use App\Web\Config\KeyboardShortcut;
use App\Web\Config\KeyboardShortcutGroup;
use App\Web\Config\SettingsDestination;
use App\Web\Config\SettingsSearchKeywords;
use App\Web\Config\TitleTagViews;
use App\Web\Models\SettingsSearchEntry;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\ViewEscape;

/**
 * The catalog behind the global settings search: every registered setting with the page,
 * the section and the label it is shown under.
 *
 * The index is read out of the view sources rather than declared here. A settings row
 * already states all three facts. The section is the `<section id>` the rail points at,
 * the label is the `<strong>` in the row's `.settings-row-key`, and the key is the literal
 * `name="…"` the control posts, which docs/SETTINGS_UI.md requires and
 * `SettingsPageTest` already enforces. A second, hand-written copy of those rows would be
 * free to disagree with the pages, and a search that sends somebody to the wrong section
 * is worse than no search.
 *
 * Two shapes name no key in their own markup, and each has one answer rather than a guess.
 * A row saving itself through the generic `/settings/save` endpoint posts its key as a
 * value, and a section that is one control has no row at all, so both declare
 * `data-setting-key` and the contract says so. The Media Tools executables are generated in
 * a loop from {@see ExternalTool}, so they are read from that enum, which is the source the
 * page's own loop reads and the same exemption `SettingsPageTest` makes.
 *
 * Page icons and ordering come from SettingsDestination. Developer keeps its own registry search.
 * A help link is never an entry, because the help panel's own search finds the page it opens.
 *
 * The parse is deployment-scoped rather than request-scoped, because the view sources
 * cannot change while the process is running, so the built list is memoized on this service
 * and a FrankenPHP worker pays for it once. A setting's stored value is deliberately not
 * part of an entry, because that changes whenever somebody saves.
 */
final class SettingsSearchIndex
{
    /** The page and the section the Media Tools executable paths are rendered under. */
    private const string TOOLS_PAGE = 'tools';
    private const string TOOLS_SECTION = 'executables';

    /**
     * Partials a page draws from outside its own folder, by page slug. Each is a list or a card
     * the controller renders into one of the page's sections, and the rows in it say which.
     */
    public const array SHARED_PARTIALS = [
        'backups' => ['partials/backup-schedule-card.php'],
        'database' => ['partials/settings-database-size.php'],
        'system-schedules' => ['partials/settings/schedules/schedule-list.php'],
    ];

    /** The page whose sections and rows are drawn in a loop over the keyboard command catalog. */
    private const string KEYBOARD_PAGE = 'keyboard';

    /** The page whose views the nav draws in a loop, and whose searched views {@see TitleTagViews} names. */
    private const string TITLE_TAGS_PAGE = 'tags';

    /** Shorter than this a term matches most of the catalog, so the popover asks for more. */
    public const int MIN_QUERY_LENGTH = 2;

    /**
     * How well a term matching one field answers what the reader typed. A label is what
     * they read on the page, so it outranks the key they never see and the description
     * they were not searching. A keyword is another name for the setting, so it ranks below
     * the label and above everything the reader did not choose to type. A term found only
     * inside a longer word, such as "port" in "Import", is the weakest answer of all.
     */
    private const int SCORE_LABEL_PREFIX = 100;
    private const int SCORE_LABEL = 60;
    private const int SCORE_KEYWORD_PREFIX = 50;
    private const int SCORE_KEYWORD = 45;
    private const int SCORE_KEY = 40;
    private const int SCORE_PLACE = 25;
    private const int SCORE_DESCRIPTION = 10;
    private const int SCORE_INSIDE_A_WORD = 5;
    /** Added when a label holds the whole query as one phrase, so "check again" finds Check Again before Check Subtitles Against. */
    private const int SCORE_LABEL_PHRASE = 30;

    /**
     * A row's description span up to its own closing tag. The capture recurses into inner
     * spans, such as an `option-name`, so the first `</span>` inside does not end it.
     */
    private const string ROW_DESCRIPTION = '/<span class="settings-row-desc[^"]*">'
        . '((?:(?!<\/?span\b).|<span\b[^>]*>(?1)<\/span>)*)<\/span>/s';

    /**
     * A button or a link that declares the setting it is, read whole: the tag, its attributes,
     * and its text. The attributes may run across a concatenation in a PHP string.
     */
    private const string ACTION = '~<(button|a)\b((?:(?><\?.*?\?>)|[^<>])*?\bdata-setting-key="[^"]*"(?:(?><\?.*?\?>)|[^<>])*)>(.*?)</\1>~s';

    /**
     * An expression a button built in a PHP string splices into its text, such as an icon,
     * which reads as nothing.
     */
    private const string CONCATENATION = "~'\\s*\\.\\s*(?:[^']*?\\s*\\.\\s*)?'~";

    /**
     * A Settings path a view writes through `SettingsPath`: a page's case, the case with later
     * steps, or another app's path, each with literal arguments only.
     */
    private const string SETTINGS_PATH = "SettingsPath::(?:(\\w+)->(?:value|then\\(((?:\\s*'(?:[^'\\\\]|\\\\.)*'\\s*,?)+)\\))|of\\(((?:\\s*'(?:[^'\\\\]|\\\\.)*'\\s*,?)+)\\))";

    /** One piece of an `OptionLines::html()` call's arguments, read at the current offset. */
    private const string OPTION_LINES_TOKEN = "/\\G(?:\\s+|'(?:[^'\\\\]|\\\\.)*'|AppVersion::(?:NAME|INITIALS)\\b|=>|[.,\\[\\]])/";

    /**
     * @var array<string, list<SettingsSearchEntry>> The entries by the command key their texts name,
     *     because one process answers people on a Mac and people on other computers.
     */
    private array $entries = [];

    /** @param string $viewsDirectory Absolute path of `src/Web/Views`. */
    public function __construct(private readonly string $viewsDirectory) {}

    /** @return list<SettingsDestination> Curated search pages in catalog order. Developer searches its raw registry separately. */
    public static function pages(): array
    {
        return array_values(array_filter(
            SettingsDestination::pages(),
            static fn(SettingsDestination $page): bool => $page !== SettingsDestination::Developer,
        ));
    }

    /**
     * Every indexed setting, a page at a time in settings-sidebar order.
     *
     * Within a page the order is the page view first and then its partials by filename,
     * which is close to the order the page draws them and is stable, which is what the
     * ranking needs of it.
     *
     * @return list<SettingsSearchEntry>
     */
    public function entries(): array
    {
        return $this->entries[CommandKey::current()->value] ??= $this->build();
    }

    /** The label the setting is shown under, or its key when no curated page shows it. */
    public function labelOf(string $key): string
    {
        foreach ($this->entries() as $entry) {
            if ($entry->key === $key) {
                return $entry->label;
            }
        }

        return $key;
    }

    /**
     * The entries matching `$query`, best first.
     *
     * A hit has to answer every term, so a second word narrows rather than widens. Entries
     * on the same score keep the catalog's order, which holds a page's rows together. An entry
     * `$drawn` answers false for is left out before the limit counts, so the entries an install
     * does not draw take no place among the hits.
     *
     * @param (\Closure(SettingsSearchEntry): bool)|null $drawn {@see SettingsSearchScope::draws()}, or null to search every entry.
     * @return list<SettingsSearchEntry>
     */
    public function search(string $query, int $limit = SettingsRegistry::SETTINGS_SEARCH_RESULT_LIMIT, ?\Closure $drawn = null): array
    {
        $terms = self::terms($query);
        if ($terms === [] || $limit < 1) {
            return [];
        }

        /** @var list<array{0: int, 1: int, 2: SettingsSearchEntry}> $scored */
        $scored = [];
        foreach ($this->entries() as $position => $entry) {
            $score = self::score($entry, $terms);
            if ($score > 0 && ($drawn === null || $drawn($entry))) {
                $scored[] = [$score, $position, $entry];
            }
        }

        usort($scored, static fn(array $a, array $b): int => [$b[0], $a[1]] <=> [$a[0], $b[1]]);

        return array_map(
            static fn(array $row): SettingsSearchEntry => $row[2],
            array_slice($scored, 0, $limit),
        );
    }

    /**
     * The query split into the terms every hit has to answer.
     *
     * A term below the minimum length is dropped rather than failing the whole query, so
     * "log level" still searches while "a" on its own asks for more.
     *
     * @return list<string>
     */
    public static function terms(string $query): array
    {
        $parts = preg_split('/\s+/', mb_strtolower(trim($query)), -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_filter(
            $parts === false ? [] : $parts,
            static fn(string $term): bool => mb_strlen($term) >= self::MIN_QUERY_LENGTH,
        ));
    }

    /**
     * The entry's score over every term, or zero when one term goes unanswered.
     *
     * @param list<string> $terms
     */
    private static function score(SettingsSearchEntry $entry, array $terms): int
    {
        $label = mb_strtolower($entry->label);
        $key = mb_strtolower($entry->key);
        $place = mb_strtolower($entry->pageTitle . ' ' . $entry->sectionTitle);
        $description = mb_strtolower($entry->description);
        $keywords = mb_strtolower(implode("\n", $entry->keywords));

        $total = 0;
        foreach ($terms as $term) {
            $score = self::termScore($term, $label, $keywords, $key, $place, $description);
            // A plural answers to its singular, so "backups" finds Backup Settings.
            if ($score === 0 && mb_strlen($term) > 3 && str_ends_with($term, 's') && !str_ends_with($term, 'ss')) {
                $score = self::termScore(mb_substr($term, 0, -1), $label, $keywords, $key, $place, $description);
            }
            if ($score === 0) {
                return 0;
            }
            $total += $score;
        }
        if (count($terms) > 1 && self::startsAWord($label, implode(' ', $terms))) {
            $total += self::SCORE_LABEL_PHRASE;
        }

        return $total;
    }

    /**
     * How well one term answers one entry, by the best field it is found in. A term at the
     * start of a word counts, and a term inside a word, such as "port" in "Import", counts
     * for less than a description does.
     */
    private static function termScore(string $term, string $label, string $keywords, string $key, string $place, string $description): int
    {
        return match (true) {
            str_starts_with($label, $term) => self::SCORE_LABEL_PREFIX,
            self::startsAWord($label, $term) => self::SCORE_LABEL,
            str_starts_with($keywords, $term) || str_contains($keywords, "\n" . $term) => self::SCORE_KEYWORD_PREFIX,
            self::startsAWord($keywords, $term) => self::SCORE_KEYWORD,
            str_contains($key, $term) => self::SCORE_KEY,
            self::startsAWord($place, $term) => self::SCORE_PLACE,
            str_contains($description, $term) => self::SCORE_DESCRIPTION,
            str_contains($label, $term) || str_contains($keywords, $term) || str_contains($place, $term) => self::SCORE_INSIDE_A_WORD,
            default => 0,
        };
    }

    /** Whether `$term` begins a word somewhere in `$text`, after its start or a non-letter. */
    private static function startsAWord(string $text, string $term): bool
    {
        $offset = 0;
        while (($at = mb_strpos($text, $term, $offset)) !== false) {
            if ($at === 0 || preg_match('/[^\p{L}\p{N}]/u', mb_substr($text, $at - 1, 1)) === 1) {
                return true;
            }
            $offset = $at + 1;
        }

        return false;
    }

    /**
     * Reads every settings view and returns what it declares.
     *
     * A key is indexed once per page, because the first row rendering it is the row that
     * page's Reset button and its rail act on. A key two pages both render is on both,
     * which is the truth about where it can be changed.
     *
     * @return list<SettingsSearchEntry>
     */
    private function build(): array
    {
        $entries = [];
        foreach (self::pages() as $page) {
            $slug = $page->value;
            $pageFile = $this->viewsDirectory . '/pages/settings/' . $slug . '.php';
            if (!is_file($pageFile)) {
                continue;
            }

            $icon = $page->icon()->classes();

            $sources = [(string) file_get_contents($pageFile)];
            foreach (glob($this->viewsDirectory . '/partials/settings/' . $slug . '/*.php') ?: [] as $partial) {
                $sources[] = (string) file_get_contents($partial);
            }
            foreach (self::SHARED_PARTIALS[$slug] ?? [] as $partial) {
                $sources[] = (string) file_get_contents($this->viewsDirectory . '/' . $partial);
            }

            $pageTitle = self::firstText($sources[0], '/<h1 class="settings-action-bar-title">(.*?)<\/h1>/s');
            $sections = $slug === self::KEYBOARD_PAGE ? self::keyboardSectionMeta() : [];
            $declarations = [];
            foreach ($sources as $source) {
                $sections += self::sectionMetaOf($source);
                foreach (self::declarationsOf($source) as $declaration) {
                    $declarations[] = $declaration;
                }
            }
            if ($slug === self::TOOLS_PAGE) {
                foreach (self::externalToolDeclarations() as $declaration) {
                    $declarations[] = $declaration;
                }
            }
            if ($slug === self::KEYBOARD_PAGE) {
                foreach (self::keyboardDeclarations() as $declaration) {
                    $declarations[] = $declaration;
                }
            }
            if ($slug === self::TITLE_TAGS_PAGE) {
                foreach (TitleTagViews::SEARCHED as $view) {
                    $declarations[] = ['keys' => [$view['key']], 'section' => '', 'label' => $view['label'], 'description' => $view['description'], 'unit' => ''];
                }
            }

            $seen = [];
            foreach ($declarations as $declaration) {
                $section = $sections[$declaration['section']] ?? ['title' => '', 'description' => ''];
                // A section that is one control, and a section entry, borrow the section's own
                // title and description, because neither has a row of its own to read them from.
                $label = $declaration['label'] !== '' ? $declaration['label'] : $section['title'];
                if ($label === '') {
                    continue;
                }
                foreach ($declaration['keys'] as $key) {
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    $entries[] = new SettingsSearchEntry(
                        key: $key,
                        page: $slug,
                        pageTitle: $pageTitle,
                        pageIcon: $icon,
                        section: $declaration['section'],
                        sectionTitle: $section['title'],
                        label: $label,
                        // Only the section's own entry carries its description, so a row or a
                        // button is never found by words the section says about the others.
                        description: $declaration['label'] !== ''
                            ? $declaration['description']
                            : $section['description'],
                        unit: $declaration['unit'],
                        keywords: SettingsSearchKeywords::of($slug, $key),
                        options: $declaration['options'] ?? [],
                    );
                }
            }
        }

        return $entries;
    }

    /**
     * The six executable-path rows the Media Tools page generates in a loop.
     *
     * Their labels and descriptions come from {@see ExternalTool}, which is where that
     * loop reads them, so the index and the page cannot disagree about what a tool is
     * called.
     *
     * @return list<array{keys: list<string>, section: string, label: string, description: string, unit: string}>
     */
    private static function externalToolDeclarations(): array
    {
        return array_map(
            static fn(ExternalTool $tool): array => [
                'keys' => [$tool->settingKey()],
                'section' => self::TOOLS_SECTION,
                'label' => $tool->label(),
                // The search shows a description plain, so a name the purpose marks is plain words here.
                'description' => NameMark::plain($tool->purpose()),
                'unit' => '',
            ],
            ExternalTool::cases(),
        );
    }

    /**
     * The Keyboard page's sections, which its view names from {@see KeyboardShortcutGroup}.
     *
     * @return array<string, array{title: string, description: string}>
     */
    private static function keyboardSectionMeta(): array
    {
        $sections = [];
        foreach (KeyboardShortcutGroup::cases() as $group) {
            $sections[$group->value] = ['title' => $group->label(), 'description' => $group->description()];
        }

        return $sections;
    }

    /**
     * The Keyboard page's rows, which its view draws in a loop over {@see KeyboardShortcut} and
     * each group's fixed keys, read from the same two sources.
     *
     * @return list<array{keys: list<string>, section: string, label: string, description: string, unit: string}>
     */
    private static function keyboardDeclarations(): array
    {
        $declarations = [];
        foreach (KeyboardShortcutGroup::cases() as $group) {
            foreach (KeyboardShortcut::cases() as $command) {
                if ($command->group() === $group) {
                    $declarations[] = [
                        'keys' => [$command->settingKey()],
                        'section' => $group->value,
                        'label' => $command->label(),
                        'description' => $command->description(),
                        'unit' => '',
                    ];
                }
            }
            foreach ($group->fixedKeys() as $fixed) {
                $declarations[] = [
                    'keys' => [$fixed['key']],
                    'section' => $group->value,
                    'label' => $fixed['label'],
                    'description' => $fixed['description'],
                    'unit' => '',
                ];
            }
        }

        return $declarations;
    }

    /**
     * Every setting one view source declares, in document order.
     *
     * Each section is an entry of its own, so a search for its title lands on it. A section
     * that declares `data-setting-key` is that control instead. Its rows follow, then the
     * buttons that declare a key, which are read first and taken out of the rows, so a row is
     * never indexed under a button's key.
     *
     * @return list<array{keys: list<string>, section: string, label: string, description: string, unit: string}>
     */
    private static function declarationsOf(string $source): array
    {
        $imports = self::importsOf($source);
        $parts = preg_split(
            '/<section class="settings-section[^"]*"([^>]*)>/',
            $source,
            -1,
            PREG_SPLIT_DELIM_CAPTURE,
        );
        if ($parts === false) {
            return [];
        }

        /** @var list<array{0: string, 1: string, 2: string}> $chunks section id, section attributes, section body */
        $chunks = [['', '', $parts[0]]];
        for ($i = 1, $count = count($parts); $i < $count; $i += 2) {
            $id = preg_match('/\sid="([a-z0-9-]+)"/', $parts[$i], $match) === 1 ? $match[1] : '';
            $chunks[] = [$id, $parts[$i], $parts[$i + 1] ?? ''];
        }

        $declarations = [];
        foreach ($chunks as [$sectionId, $attributes, $body]) {
            $sectionKeys = self::declaredKeys($attributes);
            if ($sectionKeys !== [] || $sectionId !== '') {
                $declarations[] = [
                    'keys' => $sectionKeys !== [] ? $sectionKeys : [$sectionId],
                    'section' => $sectionId,
                    'label' => '',
                    'description' => '',
                    'unit' => '',
                ];
            }

            $actions = self::actionsOf($body, $sectionId);
            $body = preg_replace(self::ACTION, '', $body) ?? $body;

            // The lookahead keeps the split on the row itself, because `settings-row-key`
            // and `settings-row-value` open with the same eleven characters. A row that
            // saves itself is a `<form>`, so both tags are matched.
            $split = preg_split('/<(?:div|form) class="settings-row(?=["\s])[^"]*"/', $body);
            if ($split === false) {
                continue;
            }
            array_shift($split);
            foreach ($split as $row) {
                $label = self::firstText($row, '/<div class="settings-row-key"(?:(?><\?.*?\?>)|[^<>])*>\s*<strong(?:\s[^>]*)?>(.*?)<\/strong>/s');
                $keys = $label !== '' ? self::keysOf($row) : [];
                if ($keys === []) {
                    continue;
                }
                $declarations[] = [
                    'keys' => $keys,
                    'section' => self::landingSection(self::openingTag($row), $sectionId),
                    'label' => $label,
                    'description' => trim(self::firstText($row, self::ROW_DESCRIPTION) . ' ' . self::optionDescriptionsOf($row)),
                    'unit' => preg_match('/SettingsUnitChip::html\(\'([a-z%\/ ]*)\'/i', $row, $unit) === 1
                        ? $unit[1]
                        : '',
                    'options' => self::optionsOf($row, $imports),
                ];
            }
            foreach ($actions as $action) {
                $declarations[] = $action;
            }
        }

        return $declarations;
    }

    /**
     * The label of each option a row's combobox writes out, as `"options" => [...]` of literal
     * `value` and `label` pairs or as a list of them that the row assigns to a variable just
     * before the combobox names it, keyed by the value. A value may be a quoted string, an enum
     * case's `->value`, or a class constant, which resolves through the view's own `use` lines.
     * Options a view builds in a loop are labeled by {@see SettingsValueLabels}.
     *
     * @param array<string, string> $imports The view's imported classes, by their short name.
     * @return array<string, string>
     */
    private static function optionsOf(string $row, array $imports): array
    {
        $opening = preg_match('/["\']options["\']\s*=>\s*\$(\w+)\s*,/', $row, $variable) === 1
            ? '/\$' . $variable[1] . '\s*=\s*\[/'
            : '/["\']options["\']\s*=>\s*\[/';
        if (preg_match($opening, $row, $start, PREG_OFFSET_CAPTURE) !== 1) {
            return [];
        }
        $open = $start[0][1] + strlen($start[0][0]) - 1;
        $depth = 0;
        $list = '';
        for ($i = $open, $length = strlen($row); $i < $length; $i++) {
            $depth += $row[$i] === '[' ? 1 : ($row[$i] === ']' ? -1 : 0);
            if ($depth === 0) {
                $list = substr($row, $open, $i - $open + 1);
                break;
            }
        }
        $quoted = '"((?:[^"\\\\]|\\\\.)*)"|\'((?:[^\'\\\\]|\\\\.)*)\'';
        $constant = '([A-Z]\w*)::(\w+)(->value)?';
        $pattern = '/\[\s*["\']value["\']\s*=>\s*(?:' . $quoted . '|' . $constant . ')\s*,\s*["\']label["\']\s*=>\s*(?:' . $quoted . ')\s*[,\]]/';
        if (preg_match_all($pattern, $list, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL) === false) {
            return [];
        }
        $options = [];
        foreach ($matches as $match) {
            $value = $match[1] ?? $match[2] ?? self::constantValue($imports[$match[3] ?? ''] ?? '', $match[4] ?? '', ($match[5] ?? null) !== null);
            $label = stripslashes($match[6] ?? $match[7] ?? '');
            if ($value !== null && $label !== '' && !isset($options[$value])) {
                $options[stripslashes($value)] = $label;
            }
        }

        return $options;
    }

    /**
     * The descriptions the options of a row's dropdown show in its open menu, each after its
     * option's name, as in "Brackets writes [TBv1].", so the search finds a row by the words a menu
     * says about its options as it finds it by its description, and the text reads as the option
     * lines under the row read before. A description is read when it is a single-quoted literal,
     * the app's name or initials, or a concatenation of them, and one built from anything else,
     * such as what Automatic picks on this computer, reads as nothing.
     */
    private static function optionDescriptionsOf(string $row): string
    {
        if (preg_match_all('~data-combo="<\?=(.*?)\?>"~s', $row, $combos) === false) {
            return '';
        }
        $label = '["\']label["\']\s*=>\s*(?:"((?:[^"\\\\]|\\\\.)*)"|\'((?:[^\'\\\\]|\\\\.)*)\')\s*,\s*';
        $description = '["\']description["\']\s*=>\s*((?:\'(?:[^\'\\\\]|\\\\.)*\'|AppVersion::(?:NAME|INITIALS)\b|\s*\.\s*)+)(?=\s*[,\]])';
        $texts = [];
        foreach ($combos[1] as $combo) {
            preg_match_all('~' . $label . $description . '~s', $combo, $options, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
            foreach ($options as $option) {
                $pieces = self::literalPieces((string) $option[3]);
                if ($pieces === null) {
                    continue;
                }
                $text = implode('', array_column($pieces, 'text'));
                // The effect reads on from the name, so its opening verb takes a small letter.
                $text = preg_match('/^[A-Z][a-z]+\s/', $text) === 1 && !str_starts_with($text, AppVersion::NAME . ' ') ? lcfirst($text) : $text;
                $texts[] = stripslashes((string) ($option[1] ?? $option[2])) . ' ' . $text;
            }
        }

        return implode(' ', $texts);
    }

    /** An enum case's value or a class constant, or null when it names neither a string nor a number. */
    private static function constantValue(string $class, string $name, bool $caseValue): ?string
    {
        if ($class === '' || !defined($class . '::' . $name)) {
            return null;
        }
        $constant = constant($class . '::' . $name);
        $value = $caseValue && $constant instanceof \BackedEnum ? $constant->value : $constant;

        return is_string($value) || is_int($value) ? (string) $value : null;
    }

    /**
     * The classes a view imports, by their short name.
     *
     * @return array<string, string>
     */
    private static function importsOf(string $source): array
    {
        preg_match_all('/^use\s+([A-Za-z0-9_\\\\]+?)(?:\s+as\s+(\w+))?;/m', $source, $matches, PREG_SET_ORDER);
        $imports = [];
        foreach ($matches as $match) {
            $class = $match[1];
            $short = ($match[2] ?? '') !== '' ? $match[2] : substr($class, (int) strrpos('\\' . $class, '\\'));
            $imports[$short] = $class;
        }

        return $imports;
    }

    /**
     * The buttons and links in one section's markup that declare a key, each named by its text.
     *
     * @return list<array{keys: list<string>, section: string, label: string, description: string, unit: string}>
     */
    private static function actionsOf(string $body, string $sectionId): array
    {
        if (preg_match_all(self::ACTION, $body, $matches, PREG_SET_ORDER) === 0) {
            return [];
        }

        $actions = [];
        foreach ($matches as $action) {
            $label = self::textOf((string) preg_replace(self::CONCATENATION, '', $action[3]));
            $keys = self::declaredKeys($action[2]);
            if ($label === '' || $keys === []) {
                continue;
            }
            $actions[] = [
                'keys' => $keys,
                'section' => self::landingSection($action[2], $sectionId),
                'label' => $label,
                'description' => '',
                'unit' => '',
            ];
        }

        return $actions;
    }

    /**
     * The section a row or a button lands in. A partial the controller renders into a section
     * of its own page has no `<section>` around it, and a button built above the section it
     * sits in is read outside it, so both say where they land.
     */
    private static function landingSection(string $attributes, string $sectionId): string
    {
        return preg_match('/\bdata-setting-section="([a-z0-9-]+)"/', $attributes, $lands) === 1 ? $lands[1] : $sectionId;
    }

    /** A row's own attributes, which run from the start of its markup to the end of its opening tag. */
    private static function openingTag(string $row): string
    {
        return preg_match('/^(?:(?><\?.*?\?>)|[^<>])*/s', $row, $tag) === 1 ? $tag[0] : '';
    }

    /**
     * The keys one row owns.
     *
     * A declared key wins, because a row that has to spell its key out is one whose control
     * does not post it. Only the row's own tag is read for it, so a button inside the row
     * that declares a key of its own does not become the row's. The control spellings come
     * next and are what the row posts. A row whose control is assembled above the markup,
     * which the automatic number field is, names no key inside its own tag, so the row's
     * references to the registry answer last. The three are ordered rather than merged, so a
     * row that posts one key is never also indexed under a key it merely consults.
     *
     * @return list<string>
     */
    private static function keysOf(string $row): array
    {
        $declared = self::declaredKeys(self::openingTag($row));
        if ($declared !== []) {
            return $declared;
        }

        $controls = self::registered(self::matches($row, [
            '/\bname="([a-z0-9_.]+)"/i',
            '/(?:\$toggle|ToggleSwitch::setting)\(\s*[\'"]([a-z0-9_.]+)[\'"]/i',
            '/[\'"]name[\'"]\s*=>\s*[\'"]([a-z0-9_.]+)[\'"]/i',
        ]));
        if ($controls !== []) {
            return $controls;
        }

        return self::registered(self::matches($row, [
            '/\$(?:adv|val|def|bound)\(\s*\'([a-z0-9_.]+)\'/i',
        ]));
    }

    /**
     * The keys a `data-setting-key` attribute names, which is more than one where a row is
     * two halves of one choice.
     *
     * A declared key need not be a registered setting. A row, a section, or a button that
     * stores nothing in the registry, such as a maintenance action or a shortcut, declares the
     * name the search and its links reach it by. Such a name is dotted, so it is never read
     * as a section id.
     *
     * @return list<string>
     */
    private static function declaredKeys(string $subject): array
    {
        if (preg_match('/\bdata-setting-key="([a-z0-9_. -]+)"/i', $subject, $match) !== 1) {
            return [];
        }

        return array_values(array_unique(preg_split('/\s+/', $match[1], -1, PREG_SPLIT_NO_EMPTY) ?: []));
    }

    /**
     * The given keys the registry declares, deduplicated and in order.
     *
     * @param list<string> $keys
     * @return list<string>
     */
    private static function registered(array $keys): array
    {
        $kept = [];
        foreach ($keys as $key) {
            if (isset(SettingsRegistry::definitions()[$key]) && !in_array($key, $kept, true)) {
                $kept[] = $key;
            }
        }

        return $kept;
    }

    /**
     * @param list<string> $patterns
     * @return list<string>
     */
    private static function matches(string $subject, array $patterns): array
    {
        $found = [];
        foreach ($patterns as $pattern) {
            if (preg_match_all($pattern, $subject, $matches) > 0) {
                foreach ($matches[1] as $value) {
                    $found[] = $value;
                }
            }
        }

        return $found;
    }

    /**
     * The sections a view declares, as section id to its title and description.
     *
     * Both spellings of `$shellSections` are read: the array literal every page opens with,
     * and the conditional assignment Media Table's development-only section uses. An
     * array with no `title` member is some other map that happens to be keyed by a slug,
     * and it is skipped.
     *
     * @return array<string, array{title: string, description: string}>
     */
    private static function sectionMetaOf(string $source): array
    {
        $sections = [];
        foreach ([
            '/\'([a-z0-9-]+)\'\s*=>\s*\[([^\[\]]*)\]/s',
            '/\$shellSections\[\'([a-z0-9-]+)\'\]\s*=\s*\[([^\[\]]*)\]/s',
        ] as $pattern) {
            if (preg_match_all($pattern, $source, $matches, PREG_SET_ORDER) === 0) {
                continue;
            }
            foreach ($matches as $match) {
                $title = self::member($match[2], 'title');
                if ($title === '') {
                    continue;
                }
                $sections[$match[1]] = [
                    'title' => $title,
                    'description' => self::member($match[2], 'description'),
                ];
            }
        }

        return $sections;
    }

    /**
     * One string member of an array literal's body, empty when it has none. A member joined
     * from literals reads as the literals, a name marked through `OptionName::html()` reads as
     * the name, and a variable between them reads as nothing.
     */
    private static function member(string $body, string $name): string
    {
        $literal = '\'(?:[^\'\\\\]|\\\\.)*\'';
        // A name a description marks through OptionName::html() reads as the name.
        $piece = '(?:OptionName::html\(\s*)?(?:' . self::SETTINGS_PATH . '|' . $literal . ')(?:\s*\))?';
        $pattern = '/\'' . $name . '\'\s*=>\s*(' . $piece . '(?:\s*\.\s*(?:' . $piece . '|\$\w+))*)/s';
        if (preg_match($pattern, $body, $match) !== 1 || preg_match_all('/' . self::SETTINGS_PATH . '|' . $literal . '/s', $match[1], $pieces, PREG_SET_ORDER) === false) {
            return '';
        }
        $text = implode('', array_map(
            static fn(array $piece): string => $piece[0][0] === "'" ? stripcslashes(substr($piece[0], 1, -1)) : self::settingsPathText($piece),
            $pieces,
        ));

        return (string) preg_replace('/\s+(?=[.,?!])/', '', $text);
    }

    /**
     * The first capture of `$pattern` as plain text, with markup, entities and runs of space
     * gone. A link helper and the app's name and initials keep their text, because both are
     * constants the index can read without executing the template. A ternary echo reads as
     * its literal fallback, which is what a page with nothing configured prints.
     */
    private static function firstText(string $source, string $pattern): string
    {
        return preg_match($pattern, $source, $match) === 1 ? self::textOf($match[1]) : '';
    }

    /** A piece of view markup as plain text, read the way {@see self::firstText()} reads a capture. */
    private static function textOf(string $source): string
    {
        $markup = preg_replace_callback(
            '~<\?=\s*OptionLines::html\((.*?)\)\s*\?>~s',
            self::optionLinesText(...),
            $source,
        ) ?? $source;
        $markup = preg_replace_callback(
            '~<\?=\s*OptionLines::listHtml\((.*?)\)\s*\?>~s',
            self::optionListText(...),
            $markup,
        ) ?? $markup;
        $markup = preg_replace_callback(
            '~<\?=\s*AppLink::html\(\s*(SettingsDestination|AppDestination)::(\w+)(.*?)\)\s*\?>~s',
            self::referenceText(...),
            $markup,
        ) ?? $markup;
        $markup = preg_replace_callback(
            "~<\\?=\\s*OptionName::html\\(\\s*(?:'((?:[^'\\\\]|\\\\.)*)'|(" . self::SETTINGS_PATH . '))\s*\);?\s*\?>~s',
            static fn(array $name): string => ViewEscape::escape(
                $name[1] !== '' ? stripcslashes($name[1]) : self::settingsPathText(array_slice($name, 2)),
            ),
            $markup,
        ) ?? $markup;
        $markup = preg_replace_callback(
            '~<\?=\s*ViewEscape::escape\(\s*' . self::SETTINGS_PATH . '\s*\);?\s*\?>~s',
            static fn(array $path): string => ViewEscape::escape(self::settingsPathText($path)),
            $markup,
        ) ?? $markup;
        // A number or a text a SettingsRegistry constant holds, such as the minutes a missed
        // schedule waits, reads as its value, because a constant is known without running the view.
        $markup = preg_replace_callback(
            '~<\?=\s*(?:ViewEscape::escape\(\s*)?SettingsRegistry::([A-Z][A-Z0-9_]*)\s*\)?;?\s*\?>~',
            static fn(array $constant): string => self::registryConstantText($constant[1], $constant[0]),
            $markup,
        ) ?? $markup;
        $markup = preg_replace_callback(
            '~<\?=\s*ViewEscape::escape\(\s*CommandKey::current\(\)->label\(\)\s*\)\s*\?>~',
            static fn(): string => ViewEscape::escape(CommandKey::current()->label()),
            $markup,
        ) ?? $markup;
        $markup = preg_replace_callback(
            '~<\?=\s*ViewEscape::escape\(\s*AppVersion::(NAME|INITIALS)\s*\);?\s*\?>~',
            static fn(array $name): string => ViewEscape::escape(
                $name[1] === 'NAME' ? AppVersion::NAME : AppVersion::INITIALS,
            ),
            $markup,
        ) ?? $markup;
        $markup = preg_replace_callback(
            '~<\?=\s*ViewEscape::escape\([^?]*\?[^:]*:\s*\'((?:[^\'\\\\]|\\\\.)*)\'\s*\);?\s*\?>~s',
            static fn(array $fallback): string => ViewEscape::escape(stripcslashes($fallback[1])),
            $markup,
        ) ?? $markup;
        // Any other echo reads as nothing, and it goes before the tags do, because an echo in
        // an attribute, such as an icon's class, ends its tag early for `strip_tags()`.
        $markup = preg_replace('~<\?(?:=|php\b).*?\?>~s', '', $markup) ?? $markup;
        $text = html_entity_decode(strip_tags($markup), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * The value of the SettingsRegistry constant `$name` as escaped text, when it is an int or a
     * string, or `$echo` unchanged, which the step after it reads as nothing.
     */
    private static function registryConstantText(string $name, string $echo): string
    {
        $qualified = SettingsRegistry::class . '::' . $name;
        if (!defined($qualified)) {
            return $echo;
        }
        $value = constant($qualified);

        return is_int($value) || is_string($value) ? ViewEscape::escape((string) $value) : $echo;
    }

    /**
     * The text an `OptionLines::html()` call prints: its lead, then each name and its effect.
     * An argument is a single-quoted literal, the app's name or initials, or a concatenation
     * of them. A call holding anything else reads as nothing, so a Settings row passes its
     * option lines as literals.
     * @param array<string> $match
     */
    private static function optionLinesText(array $match): string
    {
        $pieces = self::literalPieces($match[1]);

        return $pieces === null ? '' : ViewEscape::escape(implode(' ', array_column($pieces, 'text')));
    }

    /**
     * The text an `OptionLines::listHtml()` call prints: its lead, its items as one run that
     * commas join and a period ends, and the sentences after the list. A call holding anything
     * but literals reads as nothing, as {@see self::optionLinesText()} reads it.
     * @param array<string> $match
     */
    private static function optionListText(array $match): string
    {
        $pieces = self::literalPieces($match[1]);
        if ($pieces === null) {
            return '';
        }
        $items = array_column(array_filter($pieces, static fn(array $piece): bool => $piece['listed']), 'text');
        $outside = array_column(array_filter($pieces, static fn(array $piece): bool => !$piece['listed']), 'text');
        $lead = array_shift($outside) ?? '';

        return ViewEscape::escape(implode(' ', array_filter(
            [$lead, $items === [] ? '' : implode(', ', $items) . '.', ...$outside],
            static fn(string $part): bool => $part !== '',
            // The space keeps a sentence that the view writes after the call apart from the list.
        ))) . ' ';
    }

    /**
     * The literal arguments of a call, each with whether it stands inside the call's array, or
     * null when the call holds anything but single-quoted literals, the app's name or initials,
     * and concatenations of them.
     *
     * @return list<array{text: string, listed: bool}>|null
     */
    private static function literalPieces(string $arguments): ?array
    {
        $pieces = [];
        $piece = '';
        $listed = false;
        $offset = 0;
        while ($offset < strlen($arguments)) {
            if (preg_match(self::OPTION_LINES_TOKEN, $arguments, $token, 0, $offset) !== 1) {
                return null;
            }
            $offset += strlen($token[0]);
            $text = $token[0];
            if ($text[0] === "'") {
                $piece .= str_replace(['\\\\', "\\'"], ['\\', "'"], substr($text, 1, -1));
            } elseif ($text === 'AppVersion::NAME' || $text === 'AppVersion::INITIALS') {
                $piece .= $text === 'AppVersion::NAME' ? AppVersion::NAME : AppVersion::INITIALS;
            } elseif ($text === ',' || $text === '=>' || $text === ']' || $text === '[') {
                if ($piece !== '') {
                    $pieces[] = ['text' => $piece, 'listed' => $listed];
                }
                $piece = '';
                $listed = $text === '[' ? true : ($text === ']' ? false : $listed);
            }
        }
        if ($piece !== '') {
            $pieces[] = ['text' => $piece, 'listed' => $listed];
        }

        return $pieces;
    }

    /**
     * The text of one `SETTINGS_PATH` match, read without executing the view, or nothing when
     * it names a case `SettingsPath` does not have.
     * @param array<int, string> $match
     */
    private static function settingsPathText(array $match): string
    {
        $arguments = static function (string $list): array {
            preg_match_all("~'((?:[^'\\\\]|\\\\.)*)'~s", $list, $found);

            return array_map(stripcslashes(...), $found[1]);
        };
        if (($match[3] ?? '') !== '') {
            $steps = $arguments($match[3]);

            return count($steps) < 2 ? '' : SettingsPath::of(...$steps);
        }
        foreach (SettingsPath::cases() as $page) {
            if ($page->name === ($match[1] ?? '')) {
                $steps = ($match[2] ?? '') === '' ? [] : $arguments($match[2]);

                return $steps === [] ? $page->value : $page->then(...$steps);
            }
        }

        return '';
    }

    /**
     * Reads constant helper references without executing template PHP.
     * @param array<string> $match
     */
    private static function referenceText(array $match): string
    {
        $destinations = $match[1] === 'SettingsDestination' ? SettingsDestination::cases() : AppDestination::cases();
        foreach ($destinations as $destination) {
            if ($destination->name !== $match[2]) {
                continue;
            }
            $label = null;
            if (preg_match('~\blabel:\s*([\'"])(.*?)\1~s', $match[3], $labelMatch) === 1) {
                $label = $labelMatch[2];
            }

            return ViewEscape::escape(AppLink::text($destination, $label));
        }

        return '';
    }
}
