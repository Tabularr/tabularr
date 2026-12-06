<?php

declare(strict_types=1);

namespace Site\Content;

/**
 * The names the app draws as a button and the names it draws as a menu item, read from its
 * views and scripts.
 *
 * A guide writes both as `*Name*`, and the site draws a button with an outline and keeps a menu
 * item on one line, so a page needs to know which is which without a list kept by hand. A name
 * the app shows both ways counts as a button. A button that shows only an icon is named by its
 * `aria-label` or its `title`, and keeps its icon. A name the app also shows as a setting, a
 * task option, a heading or a tab is neither, because a guide naming it means that. So is a
 * single word the app also shows as a field label, a column, a select's option or a toggle, such
 * as Title, while a longer name such as Mark Reviewed stays a button. A setting's label that the
 * app draws on the button the setting names, such as Empty Trash, stays a button. A button whose
 * text the code fills in with a value is kept with a slot where the value goes, as Install Update's
 * `Update to {}`, and `UiNames::fills()` says which names a page may write for it. A button whose
 * text a script builds in any other way is not found, and draws as a plain name.
 *
 * A name the rule leaves plain while the app also draws it on a button, a toggle included, draws as
 * a button where a page calls it one, in its text or in its `buttons` header.
 */
final readonly class UiControls
{
    /** The elements that draw as a button when they carry the `btn` class. */
    public const string BUTTON_TAGS = 'button|a|summary';

    /**
     * The slot a name holds where the app fills in a value, such as the version in Install Update's
     * `Update to {}`, so a page may write the name with any value there.
     */
    public const string SLOT = '{}';

    /**
     * An opening tag's attributes, which may hold PHP or a template literal's `${…}` holding a `>`,
     * and, in a tag a PHP string builds, code whose `->` or `=>` holds one.
     */
    private const string ATTRIBUTES = '(?:<\?.*?\?>|\$\{[^}]*\}|[-=]>|[^>])*';

    /**
     * Two PHP strings joined with `.`, or a piece of code a PHP string joins in with `.` on both
     * sides, which may quote a key, as in `$view['label']`.
     */
    private const string JOINED = '/\'\s*\.\s*\'|\'\s*\.\s*((?:[^\'\n]|\'[^\'\n]*\')*?)\s*\.\s*\'/';

    /**
     * Two script strings joined with `+`, or a piece of code a script string joins in with `+` on
     * both sides, such as `iconHtml("close")`, in any of a script's three quotes. The pieces of a
     * join often stand on lines of their own, so the space around a `+` may break a line.
     */
    private const string SCRIPT_JOINED = '/["\'`]\s*\+\s*["\'`]|["\'`]\s*\+\s*((?:[^"\'`\n]|"[^"\n]*"|\'[^\'\n]*\')*?)\s*\+\s*["\'`]/';

    /** The ellipsis a script writes as an escape, which a menu item that opens a dialog ends with. */
    private const string ESCAPED_ELLIPSIS = '\\u2026';

    /** One quoted literal of PHP or JavaScript, its body in the last group. */
    private const string QUOTED = '(?:\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\]|\\\\.)*)"|`((?:[^`\\\\]|\\\\.)*)`)';

    /** A Font Awesome class that names a style or a size rather than a glyph. */
    private const string NOT_A_GLYPH = '/^fa-(?:solid|regular|brands|light|thin|duotone|fw|xs|sm|lg|xl|2xl|spin|pulse|beat|fade)$/';

    /**
     * @param list<string> $buttons
     * @param list<string> $menuItems
     * @param array<string, string> $iconButtons The glyph of each button that shows only an icon, by its name.
     * @param list<string> $eitherButtons The buttons whose name the app also gives a setting, an option, a heading, or a toggle.
     */
    public function __construct(
        public array $buttons,
        public array $menuItems,
        public array $iconButtons = [],
        public array $eitherButtons = [],
    ) {}

    /**
     * Reads `src/Web` and `web/assets/js/app` under the repository, and the task options'
     * labels under `src/Tasks`.
     *
     * @param list<string> $settings the labels of the settings, which are never a button or a menu item
     * @param array<string, string> $iconGlyphs The glyph of each `Icon` case, by the case's name, as an icon button draws it.
     * @param list<string> $pages the names of the app's pages, which a button that opens one may share, as
     *                            Metadata Matches is the page and the button that opens a title's dialog
     */
    public static function fromRepository(string $repository, array $settings, array $iconGlyphs = [], array $pages = []): self
    {
        $buttons     = [];
        $iconButtons = [];
        $menuItems   = [];
        $names       = [];
        $others      = [];
        $toggles     = [];
        $settingOwn  = [];
        $sources     = [...self::files($repository . '/src/Web', 'php'), ...self::files($repository . '/web/assets/js/app', 'js')];
        foreach ($sources as $file) {
            self::collect($settingOwn, self::settingButtonTexts((string) file_get_contents($file)));
        }
        self::collect($names, array_values(array_filter(
            array_map(UiNames::normalize(...), $settings),
            static fn(string $label): bool => !isset($settingOwn[$label]),
        )));
        self::collect($names, array_map(UiNames::normalize(...), $pages));
        foreach ($sources as $file) {
            $source = (string) file_get_contents($file);
            self::collect($buttons, self::buttonTexts($source));
            self::collect($toggles, self::toggleTexts($source));
            foreach (self::iconButtons($source, $iconGlyphs) as $name => $glyph) {
                $iconButtons[$name] = ($iconButtons[$name] ?? $glyph) === $glyph ? $glyph : '';
            }
            self::collect($menuItems, self::menuTexts($source));
            self::collect($names, self::headingTexts($source));
            self::collect($others, self::otherTexts($source));
        }
        // A connection's sign-in names its button in buttonLabel(), which the view echoes.
        foreach (self::files($repository . '/src/Connections', 'php') as $file) {
            if (preg_match_all('/function buttonLabel\(\)\s*:\s*string\s*\{\s*return\s+' . self::QUOTED . '\s*;/', (string) file_get_contents($file), $labels, PREG_SET_ORDER) > 0) {
                foreach ($labels as $label) {
                    $buttons[self::name(self::unescape((string) end($label)))] = true;
                }
            }
        }
        foreach (self::files($repository . '/src/Tasks', 'php') as $file) {
            if (preg_match_all('/\'label\'\s*=>\s*' . self::QUOTED . '/', (string) file_get_contents($file), $labels, PREG_SET_ORDER) > 0) {
                foreach ($labels as $label) {
                    $names[self::name(self::unescape((string) end($label)))] = true;
                }
            }
        }
        $words = array_filter($others, static fn(int|string $name): bool => !str_contains((string) $name, ' '), ARRAY_FILTER_USE_KEY);
        $veto  = $names + $words;
        unset($veto['']);

        // A name the app also writes on a button as text draws no icon, because the reader may meet either.
        $iconButtons = array_diff_key($iconButtons, $buttons);
        self::collect($buttons, array_map(strval(...), array_keys($iconButtons)));
        $eitherButtons = array_intersect_key($buttons + $toggles, $veto);
        ksort($eitherButtons, SORT_STRING);
        $buttons     = array_diff_key($buttons, $veto);
        $iconButtons = array_filter(array_intersect_key($iconButtons, $buttons), static fn(string $glyph): bool => $glyph !== '');
        $menuItems   = array_diff_key($menuItems, $buttons, $veto);
        ksort($buttons, SORT_STRING);
        ksort($iconButtons, SORT_STRING);
        ksort($menuItems, SORT_STRING);

        return new self(
            array_map(strval(...), array_keys($buttons)),
            array_map(strval(...), array_keys($menuItems)),
            $iconButtons,
            array_map(strval(...), array_keys($eitherButtons)),
        );
    }

    /**
     * The text of each `btn` toggle, a button that stays pressed, such as Details on Metadata
     * Matches. The rule draws it plain, and a page can still mean it as a button.
     *
     * @return list<string>
     */
    public static function toggleTexts(string $source): array
    {
        $texts = [];
        foreach (self::buttonTags($source) as [$attributes, $inner]) {
            if (self::hasButtonClass($attributes) && str_contains($attributes, 'aria-pressed') && !str_contains($attributes, 'role="tab"')) {
                array_push($texts, ...self::innerTexts($inner));
            }
        }

        return $texts;
    }

    /**
     * The text of each `btn` button that names a setting with `data-setting-key`, which makes the
     * button that setting's own control, so the setting's label does not take the name from it.
     *
     * @return list<string>
     */
    public static function settingButtonTexts(string $source): array
    {
        $texts = [];
        foreach (self::buttonTags($source) as [$attributes, $inner]) {
            if (self::hasButtonClass($attributes) && str_contains($attributes, 'data-setting-key=')) {
                array_push($texts, ...self::innerTexts($inner));
            }
        }

        return $texts;
    }

    /**
     * The attributes, content, and element name of each `button` and `a`, and of each `summary`
     * with the `btn` class. A summary is read on its own, so one that only wraps a button never
     * hides it.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private static function buttonTags(string $source): array
    {
        $found = [];
        foreach (['button|a', 'summary'] as $names) {
            if (preg_match_all('/<(' . $names . ')\b(' . self::ATTRIBUTES . ')>(.*?)<\/\1>/s', $source, $tags, PREG_SET_ORDER) > 0) {
                foreach ($tags as [, $name, $attributes, $inner]) {
                    if ($name !== 'summary' || self::hasButtonClass($attributes)) {
                        $found[] = [$attributes, $inner, $name];
                    }
                }
            }
        }

        return $found;
    }

    /** Whether an opening tag's attributes give it the `btn` class itself, not a class such as `sf-btn-label`. */
    public static function hasButtonClass(string $attributes): bool
    {
        return preg_match('/\bclass=(["\'])(?:[^"\']*\s)?btn(?:\s[^"\']*)?\1/', $attributes) === 1;
    }

    /**
     * Each button that shows only an icon, by the name its static `aria-label` gives it, with the
     * glyph of its icon: a Font Awesome class in its content, an `Icon` case `$iconGlyphs` names,
     * or the key in app/icons of a script's `iconHtml("key")` or `iconClasses("key")`, which
     * `$iconGlyphs` also names. A `button` element is read whatever its class, as the path bar's
     * *Clear path filter* is `path-nav-clear-path`, while a link counts only with the `btn` class,
     * because without it a person reads the link as text. A `btn` button is named by its `title`
     * or its `data-tooltip` too, but one without the class only by its `aria-label`, because a
     * tooltip alone also sits on a chip a person reads as a name. A toggle and a tab are not
     * buttons. A name two icons draw in one source has an empty glyph, and so has one that
     * different sources draw differently, because a page cannot say which the reader meets.
     *
     * @param array<string, string> $iconGlyphs
     * @return array<string, string>
     */
    public static function iconButtons(string $source, array $iconGlyphs = []): array
    {
        $found = [];
        foreach (self::buttonTags($source) as [$attributes, $inner, $element]) {
            $isBtn = preg_match('/class="[^"]*\bbtn\b/', $attributes) === 1;
            if ((!$isBtn && $element !== 'button')
                || preg_match('/aria-pressed|role="tab"/', $attributes) === 1
                || self::innerTexts($inner) !== []) {
                continue;
            }
            $name = '';
            foreach ($isBtn ? ['aria-label', 'title', 'data-tooltip'] : ['aria-label'] as $attribute) {
                if ($name === '' && preg_match('/\b' . $attribute . '="([^"<$\'`]*)"/', $attributes, $value) === 1) {
                    $name = self::name(html_entity_decode($value[1], ENT_QUOTES | ENT_HTML5));
                }
            }
            $glyph = self::glyphOf($inner, $iconGlyphs);
            if ($name !== '' && $glyph !== null) {
                $found[$name] = ($found[$name] ?? $glyph) === $glyph ? $glyph : '';
            }
        }

        return $found;
    }

    /**
     * The glyph an icon button's content draws, or null when it draws none this can read.
     *
     * @param array<string, string> $iconGlyphs The glyph of each `Icon` case by its name, and by its key in app/icons.
     */
    private static function glyphOf(string $inner, array $iconGlyphs): ?string
    {
        if (preg_match('/\bIcon::(\w+)->(?:html|classes)\(/', $inner, $case) === 1) {
            return $iconGlyphs[$case[1]] ?? null;
        }
        if (preg_match('/\bicon(?:Html|Classes)\(\s*(["\'`])([a-z0-9-]+)\1/', $inner, $key) === 1) {
            return $iconGlyphs[$key[2]] ?? null;
        }
        if (preg_match_all('/\bfa-[a-z0-9-]+/', $inner, $classes) > 0) {
            foreach ($classes[0] as $class) {
                if (preg_match(self::NOT_A_GLYPH, $class) !== 1) {
                    return $class;
                }
            }
        }

        return null;
    }

    /**
     * The text of each heading and each tab, which name a place in the app.
     *
     * @return list<string>
     */
    public static function headingTexts(string $source): array
    {
        $texts = [];
        if (preg_match_all('/<(h[1-6])\b' . self::ATTRIBUTES . '>(.*?)<\/\1>/s', $source, $headings, PREG_SET_ORDER) > 0) {
            foreach ($headings as $heading) {
                $withoutButtons = preg_replace('/<(' . self::BUTTON_TAGS . ')\b(?=' . self::ATTRIBUTES . 'class="[^"]*\bbtn\b)' . self::ATTRIBUTES . '>.*?<\/\1>/s', '', $heading[2]);
                array_push($texts, ...self::innerTexts((string) $withoutButtons));
            }
        }
        if (preg_match_all('/\$tabs\[[^\]]*\]\s*=\s*' . self::QUOTED . '/', $source, $tabs, PREG_SET_ORDER) > 0) {
            foreach ($tabs as $tab) {
                $texts[] = self::name(self::unescape((string) end($tab)));
            }
        }

        return array_values(array_filter($texts, static fn(string $text): bool => $text !== ''));
    }

    /**
     * The text of each `btn` button or link, other than a toggle or a tab, and each confirm's button.
     *
     * @return list<string>
     */
    public static function buttonTexts(string $source): array
    {
        $texts = [];
        foreach (self::buttonTags($source) as [$attributes, $inner]) {
            if (preg_match('/class="[^"]*\bbtn\b/', $attributes) === 1
                && !str_contains($attributes, 'aria-pressed')
                && !str_contains($attributes, 'role="tab"')) {
                array_push($texts, ...self::innerTexts($inner));
            }
        }
        if (preg_match_all('/data-confirm-ok="((?:<\?.*?\?>|[^"])*)"/s', $source, $confirms) > 0) {
            foreach ($confirms[1] as $inner) {
                array_push($texts, ...self::innerTexts($inner));
            }
        }
        if (preg_match_all('/\b(?:okLabel|confirmOk)\s*:([^,\n]*)|\baltOk\s*:\s*\{\s*label\s*:([^,\n]*)/', $source, $labels, PREG_SET_ORDER) > 0) {
            foreach ($labels as $label) {
                array_push($texts, ...self::literals((string) end($label)));
            }
        }

        return $texts;
    }

    /**
     * The label of each context menu item, each icon entry of an action menu, each submenu built
     * from a label and an icon, and each combobox footer button.
     *
     * An action menu is a combobox built with `checkmark` false, or a row's menu, whose button
     * draws `Icon::MoreActions`. A select's options carry no icon.
     *
     * @return list<string>
     */
    public static function menuTexts(string $source): array
    {
        $texts = [];
        if (preg_match_all('/\bctxItem\(\s*[^,]+,\s*' . self::QUOTED . '/s', $source, $items, PREG_SET_ORDER) > 0) {
            foreach ($items as $item) {
                array_push($texts, ...self::innerTexts(self::unescape((string) end($item))));
            }
        }
        if (preg_match('/[\'"]?checkmark[\'"]?\s*(?:=>|:)\s*false|\bIcon::MoreActions\b/', $source) === 1) {
            $key = static fn(string $name): string => '[\'"]?' . $name . '[\'"]?\s*(?:=>|:)\s*';
            $patterns = [
                '/' . $key('label') . self::QUOTED . '(?=[^\[\]{}\n]*' . $key('icon') . ')/',
                '/' . $key('icon') . '[^\[\]{}\n]*?' . $key('label') . self::QUOTED . '/',
            ];
            foreach ($patterns as $pattern) {
                if (preg_match_all($pattern, $source, $entries, PREG_SET_ORDER) > 0) {
                    foreach ($entries as $entry) {
                        $texts[] = self::name(self::unescape((string) end($entry)));
                    }
                }
            }
        }
        if (preg_match_all('/\$\w+\(\s*\$\w+\s*,\s*' . self::QUOTED . '\s*,\s*Icon::\w+->classes\(\)/', $source, $submenus, PREG_SET_ORDER) > 0) {
            foreach ($submenus as $submenu) {
                $texts[] = self::name(self::unescape((string) end($submenu)));
            }
        }
        if (preg_match_all('/\bfooterButton\s*:\s*\{\s*label\s*:\s*' . self::QUOTED . '/', $source, $footers, PREG_SET_ORDER) > 0) {
            foreach ($footers as $footer) {
                $texts[] = self::name(self::unescape((string) end($footer)));
            }
        }

        return array_values(array_unique(array_filter($texts, static fn(string $text): bool => $text !== '')));
    }

    /**
     * The text of each field label, column, heading, select option, tab and toggle.
     *
     * A select's option is an entry with a `value` and a `label` and no `icon`. A `btn` inside a
     * heading, as in a table's group row, is a button and names no column.
     *
     * @return list<string>
     */
    public static function otherTexts(string $source): array
    {
        $texts = [];
        if (preg_match_all('/<(label|th|h[1-6]|option|legend|summary|dt)\b(' . self::ATTRIBUTES . ')>(.*?)<\/\1>/s', $source, $elements, PREG_SET_ORDER) > 0) {
            foreach ($elements as $element) {
                if ($element[1] === 'summary' && self::hasButtonClass($element[2])) {
                    continue;
                }
                $withoutButtons = preg_replace('/<(' . self::BUTTON_TAGS . ')\b(?=' . self::ATTRIBUTES . 'class="[^"]*\bbtn\b)' . self::ATTRIBUTES . '>.*?<\/\1>/s', '', $element[3]);
                array_push($texts, ...self::innerTexts((string) $withoutButtons));
            }
        }
        if (preg_match_all('/<button\b(' . self::ATTRIBUTES . ')>(.*?)<\/button>/s', $source, $tags, PREG_SET_ORDER) > 0) {
            foreach ($tags as [, $attributes, $inner]) {
                if (preg_match('/aria-pressed|role="(?:tab|radio)"|segmented/', $attributes) === 1) {
                    array_push($texts, ...self::innerTexts($inner));
                }
            }
        }
        $key = static fn(string $name): string => '[\'"]?' . $name . '[\'"]?\s*(?:=>|:)\s*';
        if (preg_match_all('/[\[{][^\[\]{}\n]*' . $key('label') . self::QUOTED . '[^\[\]{}\n]*[\]}]/', $source, $entries, PREG_SET_ORDER) > 0) {
            foreach ($entries as $entry) {
                if (preg_match('/' . $key('(?:value|key)') . '/', $entry[0]) === 1 && preg_match('/' . $key('icon') . '/', $entry[0]) !== 1) {
                    $texts[] = self::name(self::unescape((string) end($entry)));
                }
            }
        }
        if (preg_match_all('/\$tabs\[[^\]]*\]\s*=\s*' . self::QUOTED . '/', $source, $tabs, PREG_SET_ORDER) > 0) {
            foreach ($tabs as $tab) {
                $texts[] = self::name(self::unescape((string) end($tab)));
            }
        }

        return array_values(array_filter($texts, static fn(string $text): bool => $text !== ''));
    }

    /**
     * The text of an element's content with its tags left out, and a slot where its code fills in a
     * value, as `Update to <?= $version ?>` reads `Update to {}`. Code that draws an icon leaves no
     * slot, and each branch of an `if` gives a text of its own.
     *
     * Content that is code alone, such as `<?= $busy ? 'Saving' : 'Save' ?>`, gives each of
     * the literals it echoes.
     *
     * @return list<string>
     */
    private static function innerTexts(string $inner): array
    {
        $alternatives = self::alternatives($inner);
        if ($alternatives !== []) {
            return $alternatives;
        }
        $texts = [];
        foreach (preg_split('/<\?php\b.*?\?>/s', $inner) ?: [] as $branch) {
            $text = self::name(strip_tags(self::withSlots($branch)));
            if ($text !== '') {
                $texts[] = $text;
            }
        }
        if ($texts !== []) {
            return $texts;
        }

        $texts = [];
        if (preg_match_all('/<\?=(.*?)\?>/s', $inner, $echoes) > 0) {
            foreach ($echoes[1] as $code) {
                array_push($texts, ...self::literals($code));
            }
        }

        return $texts;
    }

    /**
     * The text with a slot for each value its code fills in: an echo, a `${…}`, or a piece a PHP
     * string joins in with `.` or a script string joins in with `+`. Code that draws markup, such as `Icon::Close->html()`, a spinner, or a
     * script's `iconHtml("move-to")`, leaves nothing, and so does an element that holds a value
     * alone, such as a count badge, which a person does not read as part of the name. Slots side by
     * side make one.
     */
    private static function withSlots(string $text): string
    {
        $slot   = self::SLOT;
        $filled = static fn(string $code): string => trim($code) === '' || preg_match('/icon|spinner|(?:->|::)html\(/i', $code) === 1 ? ' ' : $slot;
        $text   = (string) preg_replace('/<(\w+)\b[^>]*>\s*(?:<\?=.*?\?>|\$\{[^}]*\})\s*<\/\1>/s', ' ', $text);
        $text   = (string) preg_replace_callback(self::JOINED, static fn(array $join): string => $filled($join[1] ?? ''), $text);
        $text   = (string) preg_replace_callback(self::SCRIPT_JOINED, static fn(array $join): string => $filled($join[1] ?? ''), $text);
        $text   = (string) preg_replace_callback('/<\?=(.*?)\?>/s', static fn(array $echo): string => $filled($echo[1]), $text);
        $text   = (string) preg_replace_callback('/\$\{([^}]*)\}/', static fn(array $value): string => $filled($value[1]), $text);
        $slots  = preg_quote(self::SLOT, '/');

        return (string) preg_replace('/' . $slots . '(?:\s*' . $slots . ')+/', self::SLOT, $text);
    }

    /**
     * The texts of a button that holds two or more spans and no text outside them, such as Run
     * and Dry Run, of which a script shows one at a time. Any other content gives none.
     *
     * @return list<string>
     */
    private static function alternatives(string $inner): array
    {
        if (preg_match_all('/<span\b[^>]*>([^<]*)<\/span>/', $inner, $spans) < 2) {
            return [];
        }
        $outside = preg_replace(['/<span\b[^>]*>[^<]*<\/span>/', '/<\?(?:php|=).*?\?>/s'], '', $inner);
        if (self::name(strip_tags((string) $outside)) !== '') {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn(string $text): string => self::name(html_entity_decode($text, ENT_QUOTES | ENT_HTML5)),
            $spans[1],
        ), static fn(string $text): bool => $text !== ''));
    }

    /**
     * Each quoted literal in a piece of code that reads as a name.
     *
     * @return list<string>
     */
    private static function literals(string $code): array
    {
        $texts = [];
        if (preg_match_all('/' . self::QUOTED . '/', $code, $literals, PREG_SET_ORDER) > 0) {
            foreach ($literals as $literal) {
                $texts[] = self::name(strip_tags(self::withSlots(self::unescape((string) end($literal)))));
            }
        }

        return array_values(array_filter($texts, static fn(string $text): bool => $text !== ''));
    }

    /** A literal's text with its escapes read, a script's escaped ellipsis included. */
    private static function unescape(string $literal): string
    {
        return stripcslashes(str_replace(self::ESCAPED_ELLIPSIS, '…', $literal));
    }

    /** The text as a name, or empty when it holds no letter. */
    private static function name(string $text): string
    {
        $name = UiNames::normalize($text);

        return preg_match('/\p{L}/u', $name) === 1 ? $name : '';
    }

    /**
     * @param array<string, true> $set
     * @param list<string>        $texts
     */
    private static function collect(array &$set, array $texts): void
    {
        foreach ($texts as $text) {
            $set[$text] = true;
        }
    }

    /**
     * @return list<string>
     */
    private static function files(string $dir, string $extension): array
    {
        if (!is_dir($dir)) {
            return [];
        }

        $files = [];
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($items as $item) {
            if ($item instanceof \SplFileInfo && $item->isFile() && $item->getExtension() === $extension) {
                $files[] = $item->getPathname();
            }
        }
        sort($files);

        return $files;
    }
}
