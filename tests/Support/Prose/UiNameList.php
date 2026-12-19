<?php

declare(strict_types=1);

namespace Tests\Support\Prose;

use App\Connections\Registry\ConnectionTypes;
use App\Core\AppVersion;
use App\Core\Platform\HostPlatform;
use App\Core\Process\ExternalTool;
use App\Core\Utils\SettingsPath;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Config\AppDestination;
use App\Web\Config\SettingsDestination;
use App\Web\Help\HelpDialog;
use App\Web\Help\HelpTopic;
use App\Web\Presenters\ScriptTaskInstall;
use App\Web\Services\SettingsSearchIndex;
use Site\Content\UiControls;
use Site\Content\UiNames;

/**
 * Every name a text of Tabularr writes in semibold with `option-name`, read from the places the
 * code already declares them, so a new setting, option, button, menu item, task, page, or dialog
 * joins the list by itself.
 *
 * Each kind of name has one source, which {@see self::SOURCES} describes for the evidence and the
 * docs. A name of Tabularr itself, of a connected app, of a media tool, of an operating system, or
 * of a container runtime such as Docker is no name of a control, so the list leaves it out, as it
 * leaves out what {@see self::isName()} says is no name.
 * `UiNamesAreMarkedTest` holds every text that can show markup to marking each name of the list.
 */
final class UiNameList
{
    /** A name longer than this is a sentence that a control happens to show. */
    private const int MAX_LENGTH = 50;

    /** A name of more words than this is a sentence as well. */
    private const int MAX_WORDS = 8;

    /** Words that end no name, so a heading cut short, such as "Copy the", is none. */
    private const array TRAILING_WORDS = ['a', 'an', 'and', 'as', 'at', 'by', 'for', 'from', 'in', 'of', 'on', 'or', 'the', 'to', 'with'];

    /** Where each kind of name comes from, for the evidence and for docs/CODING_STANDARDS.md. */
    public const array SOURCES = [
        'setting' => 'the title of every setting row on the Settings pages, as SettingsSearchIndex reads them from the views',
        'field' => 'the title of every field of a dialog or a builder, which an element whose class ends in -label shows, such as Tracks to Keep',
        'option' => 'the options of each select, segmented control, and radio group: the options SettingsSearchIndex reads on a Settings row, every option, field label, column, legend, and pressed or radio button that Site\Content\UiControls::otherTexts() reads in src/Web and web/assets/js/app, every option entry of a value and a label across lines, which holds the column widths Auto and Fit Content, and every label of an options array a view keys by value, such as Leave as Is',
        'button' => 'every button UiControls::fromRepository() reads in src/Web and web/assets/js/app, an icon button by its aria-label, such as Table Options',
        'menu item' => 'every menu item UiControls::fromRepository() reads, and every element with the menu-item class and every menu-heading in the views and scripts',
        'heading or tab' => 'every heading and tab UiControls::headingTexts() reads',
        'task' => 'the name of every task in TaskRegistry',
        'task option' => 'the label of every option of every task in TaskRegistry, the shared options of a run included, with the label of each of its choices and the heading it stands under, such as Audio Languages to Keep and Record in Trash, when it has two words or more and no digit, because a choice of one word, such as Standard, is a plain word in most sentences, and one with a digit, such as Track 1, names a value',
        'page or section' => 'the label of every SettingsDestination and AppDestination, every Settings path SettingsPath builds, and the title of every page and section SettingsSearchIndex reads',
        'dialog' => 'the title of every HelpDialog, every dialog title a view writes with ModalChrome::title(), and the aria-label of every element with role="dialog", such as the menu Table Options',
        'other app' => 'every path in another app that a text writes with SettingsPath::of(), such as Plex\'s Settings → Metadata Agents',
        'marked' => 'every name a text already writes in an option-name span, through OptionName::html() or optionNameHtml() with a literal, such as Sonarr\'s On File Import',
    ];

    /** @var array<string, self> */
    private static array $built = [];

    /**
     * @param array<string, list<string>> $kinds    Each kind's names, as the code gives them.
     * @param array<string, string>       $names    Each name of the list, with the first kind that gives it.
     * @param array<string, list<list<string>>> $byFirstWord Each name's words, by its first word, longest first.
     * @param array<string, true>         $otherNames The names of apps, tools, and systems the list leaves out.
     */
    private function __construct(
        public readonly array $kinds,
        public readonly array $names,
        private readonly array $byFirstWord,
        private readonly array $otherNames = [],
    ) {}

    /** The list for the repository at `$repository`, built once per process. */
    public static function fromRepository(string $repository): self
    {
        $key = (string) realpath($repository);
        if (!isset(self::$built[$key])) {
            self::$built[$key] = self::of(self::kindsOf($repository), self::otherNames());
        }

        return self::$built[$key];
    }

    /**
     * A list of the given names, which leaves out each name `$notNames` holds and each text
     * {@see self::isName()} refuses.
     *
     * @param array<string, list<string>> $kinds
     * @param list<string>                $notNames
     */
    public static function of(array $kinds, array $notNames = []): self
    {
        $refused = array_fill_keys(array_map(self::normalize(...), $notNames), true);
        $names = [];
        foreach ($kinds as $kind => $list) {
            foreach ($list as $text) {
                $name = self::normalize($text);
                if (!isset($refused[$name]) && self::isName($name)) {
                    $names[$name] ??= $kind;
                }
            }
        }
        ksort($names, SORT_STRING);

        $byFirstWord = [];
        foreach (array_keys($names) as $name) {
            $words = self::words((string) $name);
            $byFirstWord[$words[0][0]][] = array_column($words, 0);
        }
        foreach ($byFirstWord as &$candidates) {
            usort($candidates, static fn(array $a, array $b): int => count($b) <=> count($a));
        }
        unset($candidates);

        return new self($kinds, $names, $byFirstWord, $refused);
    }

    /**
     * The text as a name: entities read, every run of space one space, and a closing ellipsis,
     * colon, or separator such as a middle dot left off, because a menu item that opens a dialog,
     * a field label, and a status followed by another carry one that a sentence leaves out.
     */
    public static function normalize(string $text): string
    {
        $text = str_replace("\u{00A0}", ' ', UiNames::normalize($text));

        return (string) preg_replace('/[\s:·•|]+$/u', '', $text);
    }

    /**
     * Whether a text the code shows is a name a sentence can name: it starts with a capital, it
     * is short, it holds no sentence's punctuation, and it does not end on a word such as "the". A
     * dot inside a number, as in Convert Dolby Vision Profile 7 to 8.1, is no punctuation.
     * A single word in capitals or with a capital inside, such as URL or IMDb, is left out,
     * because an abbreviation or a product's name reads the same in a plain sentence.
     */
    public static function isName(string $name): bool
    {
        if ($name === '' || mb_strlen($name) > self::MAX_LENGTH || preg_match('/^\p{Lu}/u', $name) !== 1) {
            return false;
        }
        if (preg_match('/(?<!\p{N})\.|\.(?!\p{N})|[,;!?"“”()\[\]{}<>|=$]|:\s/u', $name) === 1) {
            return false;
        }
        $words = explode(' ', $name);
        if (count($words) > self::MAX_WORDS || in_array(mb_strtolower((string) end($words)), self::TRAILING_WORDS, true)) {
            return false;
        }

        return !(count($words) === 1 && preg_match('/^\p{Lu}.*\p{Lu}/u', $name) === 1);
    }

    /** Whether the word is the name of Tabularr, of a connected app, of a media tool, or of an operating system. */
    public function isOtherName(string $word): bool
    {
        return isset($this->otherNames[$word]);
    }

    /** Whether the list holds the name. */
    public function has(string $name): bool
    {
        return isset($this->names[self::normalize($name)]);
    }

    /**
     * Every name of the list in the text, longest first where two start at one word, with the
     * byte offset of each.
     *
     * A name matches whole words with the same capitals, so "Library Scan" is no match in
     * "library scans". Its last word may carry a possessive "'s", and its words are joined by
     * space alone, so a name never spans a mark or a placeholder that stands for markup.
     *
     * @return list<array{name: string, offset: int, length: int}>
     */
    public function find(string $text): array
    {
        $words = self::words($text);
        $found = [];
        for ($i = 0, $count = count($words); $i < $count; $i++) {
            foreach ($this->byFirstWord[$words[$i][0]] ?? [] as $candidate) {
                $length = count($candidate);
                if ($i + $length > $count || !self::matches($words, $i, $candidate, $text)) {
                    continue;
                }
                $last = $words[$i + $length - 1];
                $found[] = [
                    'name' => implode(' ', $candidate),
                    'offset' => $words[$i][1],
                    'length' => $last[1] + strlen($last[0]) - $words[$i][1],
                ];
                $i += $length - 1;
                continue 2;
            }
            // A possessive is a match only for a name's last word.
            $bare = (string) preg_replace('/[\'’]s$/u', '', $words[$i][0]);
            if ($bare !== $words[$i][0]) {
                foreach ($this->byFirstWord[$bare] ?? [] as $candidate) {
                    if (count($candidate) === 1) {
                        $found[] = ['name' => $bare, 'offset' => $words[$i][1], 'length' => strlen($bare)];
                        continue 2;
                    }
                }
            }
        }

        return $found;
    }

    /**
     * Whether the candidate's words follow from word `$at`, each pair joined by space alone, and
     * the last allowed a possessive.
     *
     * @param list<array{0: string, 1: int}> $words
     * @param list<string>                   $candidate
     */
    private static function matches(array $words, int $at, array $candidate, string $text): bool
    {
        $length = count($candidate);
        for ($j = 0; $j < $length; $j++) {
            $word = $words[$at + $j][0];
            $last = $j === $length - 1;
            if ($word !== $candidate[$j] && !($last && $length > 1 && preg_replace('/[\'’]s$/u', '', $word) === $candidate[$j])) {
                return false;
            }
            if ($j > 0) {
                $endOfPrevious = $words[$at + $j - 1][1] + strlen($words[$at + $j - 1][0]);
                $between = substr($text, $endOfPrevious, $words[$at + $j][1] - $endOfPrevious);
                if (preg_match('/^[\s\x{00A0}]+$/u', $between) !== 1) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The words of a text with their byte offsets. A word is a run of letters and digits that may
     * hold an apostrophe, a hyphen, a slash, or a dot, and an ampersand, a plus, and an arrow are
     * words of their own, so Scan & Update and Settings → Libraries match whole.
     *
     * @return list<array{0: string, 1: int}>
     */
    public static function words(string $text): array
    {
        preg_match_all('/[\p{L}\p{N}](?:[\p{L}\p{N}\'’\/.\-]*[\p{L}\p{N}])?(?:[\'’]s)?|[&+→]/u', $text, $matches, PREG_OFFSET_CAPTURE);

        return $matches[0];
    }

    /**
     * The names of Tabularr, of each connected app, of each media tool, and of each operating
     * system Tabularr runs on, which no text marks.
     *
     * @return list<string>
     */
    private static function otherNames(): array
    {
        $names = [AppVersion::NAME];
        foreach (ConnectionTypes::all() as $type) {
            $names[] = $type->label;
        }
        foreach (ExternalTool::cases() as $tool) {
            $names[] = $tool->label();
        }
        foreach ([HostPlatform::Windows, HostPlatform::Linux, HostPlatform::MacOs] as $platform) {
            $names[] = $platform->familyName();
        }
        foreach ([ScriptTaskInstall::Docker, ScriptTaskInstall::DockerDesktop, ScriptTaskInstall::Podman] as $runtime) {
            $names[] = $runtime->label();
        }

        return $names;
    }

    /**
     * Each kind's names, read from the repository.
     *
     * @return array<string, list<string>>
     */
    private static function kindsOf(string $repository): array
    {
        $kinds = array_fill_keys(array_keys(self::SOURCES), []);

        $storedLabels = [];
        foreach ((new SettingsSearchIndex($repository . '/src/Web/Views'))->entries() as $entry) {
            $kinds['setting'][] = $entry->label;
            if ($entry->isStored()) {
                $storedLabels[] = $entry->label;
            }
            foreach ($entry->options as $option) {
                $kinds['option'][] = $option;
            }
            $kinds['page or section'][] = $entry->pageTitle;
            $kinds['page or section'][] = $entry->sectionTitle;
        }

        $controls = UiControls::fromRepository($repository, $storedLabels);
        $kinds['button'] = [...$controls->buttons, ...$controls->eitherButtons];
        $kinds['menu item'] = $controls->menuItems;

        foreach ((new TaskRegistry())->all() as $definition) {
            $kinds['task'][] = $definition->getLabel();
            foreach ([...$definition->getOptionsSchema(), ...$definition->getMasterOptionsSchema()] as $option) {
                if (!is_array($option)) {
                    continue;
                }
                $labels = [];
                foreach (['label', 'heading', 'zero_label'] as $field) {
                    $labels[] = $option[$field] ?? null;
                }
                foreach (is_array($option['options'] ?? null) ? $option['options'] : [] as $choice) {
                    $labels[] = is_array($choice) ? $choice['label'] ?? null : null;
                }
                foreach ($labels as $label) {
                    if (is_string($label) && str_contains(trim($label), ' ') && preg_match('/\d/', $label) !== 1) {
                        $kinds['task option'][] = $label;
                    }
                }
            }
        }

        foreach (SettingsDestination::cases() as $destination) {
            $kinds['page or section'][] = $destination->label();
        }
        foreach (SettingsPath::cases() as $path) {
            $kinds['page or section'][] = $path->value;
        }
        foreach (AppDestination::cases() as $destination) {
            $kinds['page or section'][] = $destination->label();
        }
        $kinds['page or section'][] = HelpTopic::MEDIA_TABLE_LABEL;

        foreach (HelpDialog::cases() as $dialog) {
            $kinds['dialog'][] = $dialog->title();
        }

        foreach ([...self::files($repository . '/src/Web', 'php'), ...self::files($repository . '/web/assets/js/app', 'js')] as $file) {
            $source = (string) file_get_contents($file);
            array_push($kinds['field'], ...self::fieldLabels($source));
            array_push($kinds['option'], ...UiControls::otherTexts($source), ...self::optionEntries($source), ...self::keyedOptions($source));
            array_push($kinds['heading or tab'], ...UiControls::headingTexts($source));
            array_push($kinds['menu item'], ...self::menuElementTexts($source));
            array_push($kinds['dialog'], ...self::literalArguments($source, '/\bModalChrome::title\(\s*/'), ...self::dialogLabels($source));
            array_push($kinds['marked'], ...self::markedTexts($source));
            array_push($kinds['other app'], ...self::otherAppPaths($source));
        }

        return array_map(static fn(array $names): array => array_values(array_unique($names)), $kinds);
    }

    /**
     * The text of each element with the `menu-item` class whose name is a literal span, and of
     * each `menu-heading`, which a menu shows without a script naming it.
     *
     * @return list<string>
     */
    private static function menuElementTexts(string $source): array
    {
        $texts = [];
        if (preg_match_all('/<(label|button|a|div|li)\b[^>]*\bclass="[^"]*\bmenu-item\b[^"]*"[^>]*>(.*?)<\/\1>/s', $source, $items, PREG_SET_ORDER) > 0) {
            foreach ($items as $item) {
                if (preg_match('/<span\b[^>]*>([^<>]+)<\/span>/', $item[2], $span) === 1) {
                    $texts[] = $span[1];
                }
            }
        }
        if (preg_match_all('/class="[^"]*\bmenu-heading\b[^"]*"[^>]*>([^<>]+)</', $source, $headings) > 0) {
            array_push($texts, ...$headings[1]);
        }

        return $texts;
    }

    /**
     * The label of each option entry with a `value` and a `label`, in PHP or a script, that runs
     * across lines, such as the column width Fit Content, which `UiControls::otherTexts()` reads
     * only on one line.
     *
     * @return list<string>
     */
    private static function optionEntries(string $source): array
    {
        $key = static fn(string $name): string => '[\'"]?' . $name . '[\'"]?\s*(?:=>|:)\s*';
        $pattern = '/[\[{]\s*' . $key('value') . '[^,\[\]{}]+,\s*' . $key('label') . '(?:\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\]|\\\\.)*)")\s*,?\s*[\]}]/s';
        if (preg_match_all($pattern, $source, $entries, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL) === 0) {
            return [];
        }

        return array_map(static fn(array $entry): string => stripcslashes($entry[1] ?? $entry[2] ?? ''), $entries);
    }

    /**
     * The literal text of each element whose class ends in `-label`, which titles a field of a
     * dialog or a builder, such as Tracks to Keep, and a part of a control, such as a menu item's
     * name.
     *
     * @return list<string>
     */
    private static function fieldLabels(string $source): array
    {
        if (preg_match_all('/\bclass="[^"<>]*\b[a-z][\w-]*-label\b[^"<>]*"(?:[^<>]|<\?=.*?\?>)*>\s*([^<>$?{}"\\\\]+?)\s*</', $source, $labels) === 0) {
            return [];
        }

        return $labels[1];
    }

    /**
     * Each label of an options array a view keys by value, such as
     * `$modesOptions = ['leave' => 'Leave as Is', ...]`, which a segmented control or a select
     * shows.
     *
     * @return list<string>
     */
    private static function keyedOptions(string $source): array
    {
        if (preg_match_all('/\$\w*[Oo]ptions\s*=\s*\[((?:\s*\'[\w-]*\'\s*=>\s*\'(?:[^\'\\\\]|\\\\.)*\'\s*,?)+)\s*\]/', $source, $arrays) === 0) {
            return [];
        }
        $labels = [];
        foreach ($arrays[1] as $entries) {
            preg_match_all('/=>\s*\'((?:[^\'\\\\]|\\\\.)*)\'/', $entries, $values);
            array_push($labels, ...array_map(stripcslashes(...), $values[1]));
        }

        return $labels;
    }

    /**
     * The `aria-label` of each element with `role="dialog"`, such as the menu Table Options,
     * which names a dialog that draws no title.
     *
     * @return list<string>
     */
    private static function dialogLabels(string $source): array
    {
        if (preg_match_all('/<\w+\b(?=[^<>]*\brole="dialog")[^<>]*\baria-label="([^"<>$?{}]+)"/', $source, $labels) === 0) {
            return [];
        }

        return $labels[1];
    }

    /**
     * The text of each `option-name` span whose content is literal, and the literal of each
     * `OptionName::html()` and `optionNameHtml()` call.
     *
     * @return list<string>
     */
    private static function markedTexts(string $source): array
    {
        $texts = [];
        if (preg_match_all('/class=\\\\?"option-name\\\\?">([^<>$?{}"\\\\]+)<\/span>/', $source, $spans) > 0) {
            array_push($texts, ...$spans[1]);
        }

        return [...$texts, ...self::literalArguments($source, '/\b(?:OptionName::html|optionNameHtml)\(\s*/')];
    }

    /**
     * Each path a source writes through `SettingsPath::of()` with literal steps, joined as the
     * arrows join it.
     *
     * @return list<string>
     */
    private static function otherAppPaths(string $source): array
    {
        $paths = [];
        if (preg_match_all("~SettingsPath::of\\(((?:\\s*'[^'\\\\]*'\\s*,?)+)\\)~", $source, $calls) > 0) {
            foreach ($calls[1] as $arguments) {
                preg_match_all("~'([^']*)'~", $arguments, $steps);
                $paths[] = SettingsPath::of(...$steps[1]);
            }
        }

        return $paths;
    }

    /**
     * The literal first argument of each call `$opening` finds.
     *
     * @return list<string>
     */
    private static function literalArguments(string $source, string $opening): array
    {
        $pattern = substr($opening, 0, -1) . '(?:\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\]|\\\\.)*)")\s*[,)]/';
        if (preg_match_all($pattern, $source, $calls, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL) === 0) {
            return [];
        }

        return array_map(static fn(array $call): string => stripcslashes($call[1] ?? $call[2] ?? ''), $calls);
    }

    /** @return list<string> */
    private static function files(string $directory, string $extension): array
    {
        $files = [];
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($items as $item) {
            if ($item instanceof \SplFileInfo && $item->isFile() && $item->getExtension() === $extension) {
                $files[] = str_replace('\\', '/', $item->getPathname());
            }
        }
        sort($files);

        return $files;
    }
}
