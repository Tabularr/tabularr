<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The settings views are built from the shared vocabulary in docs/SETTINGS_UI.md and
 * nothing else.
 *
 * It reads the view sources rather than rendering them, in the same way
 * `SettingsPageTest` does, because the things it refuses are spellings: a raw `<select>`
 * where every choice is the combobox script, a class on an input that no shared recipe
 * defines, and, on a page the contract's status table marks as on the shell, a leftover of
 * the layout that page left behind. A page is on the shell when the table says so, so
 * marking a page done in the document is what turns these checks on for it, and a page
 * cannot be marked done while it still carries the old markup.
 *
 * The status table is parsed rather than restated here. Every settings view has a row in
 * it, and a view with no row fails, so the document cannot fall behind the tree.
 */
final class SettingsViewsUseTheSharedControlsTest extends TestCase
{
    private const string VIEWS_DIR = __DIR__ . '/../../../../src/Web/Views';
    private const string CONTRACT = __DIR__ . '/../../../../docs/SETTINGS_UI.md';

    /** The status the table gives a page that renders through the shell. */
    private const string ON_THE_SHELL = 'On the shell';

    /** The classes the shared vocabulary puts on an `<input>` or a `<textarea>` on a page on the shell. */
    private const array SHELL_INPUT_CLASSES = ['control', 'control--mono', 'control--sm', 'control--static', 'settings-input-path', 'search-field-input', 'segmented-control__input'];

    /** The stylesheets that define the settings family's input recipes, for a page not yet on the shell. */
    private const string CSS_GLOB = __DIR__ . '/../../../../web/assets/css/app/settings*.css';

    /** Spellings of the layout the shell replaces. None may appear on a page that is on it. */
    private const array LEGACY_MARKUP = [
        'settings-sections',
        'settings-section-heading',
        'settings-section-hr',
        'settings-subsection',
        'switch-label">Enabled',
        'switch-label">Disabled',
    ];

    /** @return array<string, array{string}> every settings view, by slug */
    public static function viewProvider(): array
    {
        $cases = [];
        foreach (self::viewSlugs() as $slug) {
            $cases[$slug] = [$slug];
        }

        return $cases;
    }

    /** @return array<string, array{string}> the views the contract marks as on the shell */
    public static function shellPageProvider(): array
    {
        $cases = [];
        foreach (self::statusTable() as $slug => $status) {
            if ($status === self::ON_THE_SHELL) {
                $cases[$slug] = [$slug];
            }
        }

        return $cases;
    }

    public function testEverySettingsViewHasARowInTheStatusTable(): void
    {
        $table = self::statusTable();

        self::assertNotSame([], $table, 'The status table in docs/SETTINGS_UI.md parsed to nothing.');
        self::assertSame(
            [],
            array_values(array_diff(self::viewSlugs(), array_keys($table))),
            'Settings views with no row in the status table of docs/SETTINGS_UI.md.',
        );
        self::assertSame(
            [],
            array_values(array_diff(array_keys($table), self::viewSlugs())),
            'Rows in the status table of docs/SETTINGS_UI.md that name no settings view.',
        );
        self::assertContains(self::ON_THE_SHELL, $table, 'No page is on the shell, so the shell checks run against nothing.');
    }

    /** Every choice is the combobox script, on every page, so one row cannot draw the platform's own control. */
    #[DataProvider('viewProvider')]
    public function testNoSettingsViewRendersARawSelect(string $slug): void
    {
        foreach (self::viewFilesFor($slug) as $file) {
            self::assertDoesNotMatchRegularExpression(
                '/<select\b/i',
                self::withoutComments((string) file_get_contents($file)),
                sprintf('%s renders a raw <select>. Every choice is a [data-combo] combobox.', $this->relative($file)),
            );
        }
    }

    /**
     * An input carries a class a settings stylesheet or the shared vocabulary defines, or a
     * `js-` hook, or none.
     *
     * On a page on the shell the choice is narrower: the shared vocabulary alone.
     * A class no settings stylesheet defines is either a typo or a recipe borrowed from
     * another module, and both are what this refuses.
     */
    #[DataProvider('viewProvider')]
    public function testNoSettingsViewPutsAnAdHocClassOnAnInput(string $slug): void
    {
        $onTheShell = (self::statusTable()[$slug] ?? '') === self::ON_THE_SHELL;
        $allowed = $onTheShell ? self::SHELL_INPUT_CLASSES : [...self::settingsStylesheetClasses(), ...self::SHELL_INPUT_CLASSES];

        $offenders = [];
        foreach (self::viewFilesFor($slug) as $file) {
            $source = self::withoutComments((string) file_get_contents($file));
            preg_match_all('/<(?:input|textarea)\b[^>]*\sclass="([^"]*)"/i', $source, $matches);
            foreach ($matches[1] as $classAttribute) {
                // A class written by PHP, such as the scalar page's `$inputClass`, is decided by
                // the page's field definition and read as its literal part.
                $literal = trim((string) preg_replace('/<\?(?:php|=).*?\?>/s', ' ', $classAttribute));
                foreach (preg_split('/\s+/', $literal, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $class) {
                    if (str_starts_with($class, 'js-') || in_array($class, $allowed, true)) {
                        continue;
                    }
                    $offenders[] = $this->relative($file) . ': ' . $class;
                }
            }
        }

        self::assertSame(
            [],
            $offenders,
            sprintf(
                'Inputs on the %s page carry a class the settings vocabulary does not define%s. A new control '
                . 'recipe is added to settings-shell.css and to docs/SETTINGS_UI.md first: %s',
                $slug,
                $onTheShell ? ' for a page on the shell (' . implode(', ', self::SHELL_INPUT_CLASSES) . ')' : '',
                implode('; ', $offenders),
            ),
        );
    }

    /** A page on the shell is a `.settings-page` wrapper and carries nothing of the layout it left. */
    #[DataProvider('shellPageProvider')]
    public function testAPageOnTheShellCarriesNoLegacyMarkup(string $slug): void
    {
        $page = (string) file_get_contents(self::VIEWS_DIR . '/pages/settings/' . $slug . '.php');
        self::assertMatchesRegularExpression(
            '/class="settings-page( settings-page--wide)?"/',
            $page,
            sprintf('The %s page is marked on the shell but its wrapper is not a plain settings-page.', $slug),
        );
        // A wide page, whose content is a table or a master and detail, renders no rail.
        if (!self::isWidePage($slug)) {
            self::assertStringContainsString('$shellRail(', $page, sprintf('The %s page renders no section rail.', $slug));
        }

        foreach (self::viewFilesFor($slug) as $file) {
            $source = (string) file_get_contents($file);
            foreach (self::LEGACY_MARKUP as $legacy) {
                self::assertStringNotContainsString(
                    $legacy,
                    $source,
                    sprintf('%s still carries "%s", which the shell replaces.', $this->relative($file), $legacy),
                );
            }
        }
    }

    /** Every section on a shell page has an id the rail can point at and a header from `$sectionHead()`. */
    #[DataProvider('shellPageProvider')]
    public function testEverySectionOnAShellPageIsAddressable(string $slug): void
    {
        $sections = 0;
        foreach (self::viewFilesFor($slug) as $file) {
            $source = (string) file_get_contents($file);
            preg_match_all('/<section class="settings-section[^"]*"([^>]*)>/', $source, $matches);
            foreach ($matches[1] as $attributes) {
                $sections++;
                // A section drawn once per entry of a list, as a page of groups draws each
                // group, takes its id from one variable that its `$sectionHead()` call names too.
                self::assertMatchesRegularExpression(
                    '/\sid="(?:[a-z0-9-]+"|<\?= ViewEscape::escape\(\$[a-zA-Z]+\) \?$)/',
                    $attributes,
                    sprintf('%s has a section with no id, so the rail cannot reach it.', $this->relative($file)),
                );
            }
            self::assertSame(
                count($matches[1]),
                preg_match_all('/\$sectionHead\(/', $source),
                sprintf('%s: every section renders its header through $sectionHead().', $this->relative($file)),
            );
        }

        // A wide page whose content is one master and detail has no section to address.
        if (self::isWidePage($slug) && $sections === 0) {
            return;
        }
        self::assertGreaterThan(0, $sections, sprintf('The %s page renders no section.', $slug));
    }

    /** Whether the page opts into the wide shape, which the contract lets render no rail. */
    private static function isWidePage(string $slug): bool
    {
        $page = (string) file_get_contents(self::VIEWS_DIR . '/pages/settings/' . $slug . '.php');

        return str_contains($page, 'class="settings-page settings-page--wide"');
    }

    /**
     * `| Page | View | Status |` rows of the contract, as slug to status.
     *
     * @return array<string, string>
     */
    private static function statusTable(): array
    {
        $doc = (string) file_get_contents(self::CONTRACT);
        $rows = [];
        if (preg_match_all('/^\|\s*[^|]+\|\s*`([a-z0-9-]+)\.php`\s*\|\s*([^|]+?)\s*\|/m', $doc, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $rows[$match[1]] = $match[2];
            }
        }

        return $rows;
    }

    /** The source with every PHP comment removed, so a `<select>` mentioned in prose is not a control. */
    private static function withoutComments(string $source): string
    {
        $kept = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }
                $kept .= $token[1];
                continue;
            }
            $kept .= $token;
        }

        return $kept;
    }

    /**
     * Every class the settings stylesheets select, which is the vocabulary a page not yet on
     * the shell may put on an input.
     *
     * @return list<string>
     */
    private static function settingsStylesheetClasses(): array
    {
        $classes = [];
        foreach (glob(self::CSS_GLOB) ?: [] as $stylesheet) {
            if (preg_match_all('/\.([a-z][a-z0-9_-]*)/', (string) file_get_contents($stylesheet), $matches) > 0) {
                foreach ($matches[1] as $class) {
                    $classes[$class] = true;
                }
            }
        }

        return array_keys($classes);
    }

    /** @return list<string> */
    private static function viewSlugs(): array
    {
        $slugs = [];
        foreach (glob(self::VIEWS_DIR . '/pages/settings/*.php') ?: [] as $file) {
            $slugs[] = basename($file, '.php');
        }
        sort($slugs);

        return $slugs;
    }

    /**
     * The page and, for a page split into sections, its partials.
     *
     * @return list<string>
     */
    private static function viewFilesFor(string $slug): array
    {
        $files = [self::VIEWS_DIR . '/pages/settings/' . $slug . '.php'];
        foreach (glob(self::VIEWS_DIR . '/partials/settings/' . $slug . '/*.php') ?: [] as $partial) {
            $files[] = $partial;
        }

        return $files;
    }

    private function relative(string $file): string
    {
        return str_replace('\\', '/', substr($file, strlen(self::VIEWS_DIR) + 1));
    }
}
