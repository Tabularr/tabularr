<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\ReadsFolders;

/**
 * Every `btn--*` modifier the app writes into markup has a rule in a stylesheet.
 *
 * A modifier with no rule fails silently, because the button renders at the base `.btn`
 * size and nothing reports it. The views and the JS that builds buttons are scanned as
 * source text, and the definitions are read from every stylesheet under web/assets/css.
 */
#[ReadsFolders('web/assets/css', 'web/assets/js/app')]
final class ButtonModifiersAreDefinedTest extends TestCase
{
    /** Directory to extension. Everywhere the app builds markup. */
    private const array SCAN_ROOTS = [
        'src' => 'php',
        'web/assets/js/app' => 'js',
    ];

    private const string CSS_ROOT = 'web/assets/css';

    /** A `btn--` class that starts a class name, so `path-nav-btn--history` is not one. */
    private const string USE_PATTERN = '/(?<![\w-])btn--[a-z0-9]+(?:-[a-z0-9]+)*/';

    private const string RULE_PATTERN = '/\.(btn--[a-z0-9]+(?:-[a-z0-9]+)*)/';

    /** A `btn-` class with one dash, such as `btn-primary`, captured without its prefix. */
    private const string SINGLE_DASH_PATTERN = '/(?<![\w-])btn-([a-z0-9]+(?:-[a-z0-9]+)*)(?![\w-])/';

    public function testEveryButtonModifierInMarkupHasARule(): void
    {
        $defined = self::definedModifiers();
        $offenders = [];
        foreach (self::usages() as $usage) {
            if (!isset($defined[$usage['modifier']])) {
                $offenders[] = $usage['path'] . ':' . $usage['line'] . ' ' . $usage['modifier'];
            }
        }

        self::assertSame(
            [],
            $offenders,
            "These buttons carry a modifier no stylesheet under web/assets/css defines, so they\n"
            . "render at the base .btn size. Add the size or variant to buttons.css, or drop the class.\n"
            . implode("\n", $offenders),
        );
    }

    /**
     * A `btn-` class spelled with one dash is a typo for a modifier when `btn--` of the same
     * name is defined. It matches no rule, so the button renders as a plain `.btn`.
     */
    public function testNoMarkupSpellsAModifierWithOneDash(): void
    {
        $defined = self::definedModifiers();
        $offenders = [];
        foreach (self::SCAN_ROOTS as $root => $extension) {
            foreach (self::sourceFiles($root, $extension) as $relativePath => $file) {
                $source = (string) file_get_contents($file->getPathname());
                preg_match_all(self::SINGLE_DASH_PATTERN, $source, $matches, PREG_OFFSET_CAPTURE);
                foreach ($matches[1] as [$name, $offset]) {
                    if (isset($defined['btn--' . $name])) {
                        $line = substr_count($source, "\n", 0, $offset) + 1;
                        $offenders[] = $relativePath . ':' . $line . ' btn-' . $name;
                    }
                }
            }
        }

        self::assertSame(
            [],
            $offenders,
            "These classes spell a defined button modifier with one dash, so no rule matches them.\n"
            . "Write the modifier as btn--<name>.\n"
            . implode("\n", $offenders),
        );
    }

    /** The scan reaches the markup and the stylesheets, so an empty offender list is never a vacuous pass. */
    public function testTheGuardSeesTheButtonsAndTheirRules(): void
    {
        $defined = self::definedModifiers();
        foreach (['btn--sm', 'btn--xs', 'btn--icon', 'btn--ghost'] as $modifier) {
            self::assertArrayHasKey($modifier, $defined, "$modifier is no longer found in any stylesheet");
        }

        self::assertGreaterThan(300, count(self::usages()), 'the scan found almost no button modifiers');
    }

    /** A destructive button outside the confirm dialog is the .btn--danger outline. */
    public function testTheSolidDangerButtonBelongsToTheConfirmDialog(): void
    {
        $paths = array_column(
            array_filter(self::usages(), static fn(array $usage): bool => $usage['modifier'] === 'btn--primary-danger'),
            'path',
        );

        self::assertSame(['web/assets/js/app/confirm.js'], array_values(array_unique($paths)));
    }

    public function testThePatternReadsWholeClassNamesOnly(): void
    {
        self::assertSame(
            ['btn--xs', 'btn--primary-danger', 'btn--sm'],
            self::modifiersIn('<button class="btn btn--xs">'
                . ' el.className = "btn btn--primary-danger";'
                . ' classList.add(\'btn--sm\')'),
        );
        self::assertSame(
            [],
            self::modifiersIn('class="path-nav-btn path-nav-btn--history settings-save-btn--pulse btn--"'),
        );
    }

    /** @return list<string> */
    private static function modifiersIn(string $source): array
    {
        preg_match_all(self::USE_PATTERN, $source, $matches);

        return $matches[0];
    }

    /** @return list<array{path: string, line: int, modifier: string}> */
    private static function usages(): array
    {
        $usages = [];
        foreach (self::SCAN_ROOTS as $root => $extension) {
            foreach (self::sourceFiles($root, $extension) as $relativePath => $file) {
                $source = (string) file_get_contents($file->getPathname());
                preg_match_all(self::USE_PATTERN, $source, $matches, PREG_OFFSET_CAPTURE);
                foreach ($matches[0] as [$modifier, $offset]) {
                    $line = substr_count($source, "\n", 0, $offset) + 1;
                    $usages[] = ['path' => $relativePath, 'line' => $line, 'modifier' => $modifier];
                }
            }
        }

        return $usages;
    }

    /** @return array<string, true> every modifier a stylesheet selector names */
    private static function definedModifiers(): array
    {
        $defined = [];
        foreach (self::sourceFiles(self::CSS_ROOT, 'css') as $file) {
            preg_match_all(self::RULE_PATTERN, (string) file_get_contents($file->getPathname()), $matches);
            foreach ($matches[1] as $modifier) {
                $defined[$modifier] = true;
            }
        }

        return $defined;
    }

    /** @return array<string, SplFileInfo> keyed by repo-relative, `/`-separated path */
    private static function sourceFiles(string $root, string $extension): array
    {
        $repoRoot = dirname(__DIR__, 4);
        $files = [];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repoRoot . '/' . $root)) as $file) {
            if (!$file->isFile() || $file->getExtension() !== $extension) {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($repoRoot) + 1));
            $files[$relative] = $file;
        }

        return $files;
    }
}
