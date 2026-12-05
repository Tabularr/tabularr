<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Docs\DocsTree;

/**
 * Every CSS custom property a topic doc names is one the stylesheets, the scripts, or the views
 * define or read, so a doc never sends a developer to a token that was renamed or removed.
 *
 * A doc writes a token in backticks, as `--border-muted`, and it writes a command line option the
 * same way, as `--data-root`. A name counts as a token when its first word starts a property a
 * stylesheet defines, such as `border` or `accent`, and then it has to appear in the code. A name
 * that starts no family, such as `--zap` or `--keep-going`, is an option and is left alone. The
 * code read is the stylesheets, the app's scripts, `src/`, the tools, and the task runner's
 * options, because an option can share a token's first word, as `--data-root` and
 * `--file-source` do.
 */
final class DocsNameDefinedTokensTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /**
     * Names a doc gives on purpose as names that do not exist, each with the reason.
     *
     * @var array<string, string>
     */
    private const array NOT_TOKENS = [
        '--bg' => 'The token grammar says a background without a tone names its level, so --bg is not a token.',
        '--accent-mix' => 'STYLE_GUIDELINES lists it among the hover tokens that do not exist.',
        '--ctl-hover-wash' => 'STYLE_GUIDELINES lists it among the hover tokens that do not exist.',
        '--ctl-hover-base' => 'STYLE_GUIDELINES lists it among the hover tokens that do not exist.',
        '--ctl-danger-wash' => 'STYLE_GUIDELINES lists it among the hover tokens that do not exist.',
    ];

    private const string NAME = '--[a-z][a-z0-9-]*[a-z0-9]';

    /** @var array<string, true>|null */
    private static ?array $families = null;

    /** @var array<string, true>|null */
    private static ?array $code = null;

    public function testEveryTokenATopicDocNamesIsInTheCode(): void
    {
        $code = self::code();
        $families = self::families();
        $missing = [];
        $checked = 0;
        foreach ((new DocsTree(self::ROOT))->topicDocs() as $path) {
            foreach (self::tokensNamedIn((string) file_get_contents(self::ROOT . '/' . $path), $families) as $name) {
                $checked++;
                if (!isset(self::NOT_TOKENS[$name]) && !isset($code[$name])) {
                    $missing[] = $path . ': ' . $name;
                }
            }
        }

        self::assertGreaterThan(200, $checked, 'The docs named almost no token, so the scan read nothing.');
        self::assertSame([], $missing, 'These docs name a CSS custom property that no stylesheet, script, or view defines or reads.');
    }

    /** Each name the list excuses is still one a doc gives, so the list never outlives its reason. */
    public function testEveryExcusedNameIsStillInADoc(): void
    {
        $docs = '';
        foreach ((new DocsTree(self::ROOT))->topicDocs() as $path) {
            $docs .= (string) file_get_contents(self::ROOT . '/' . $path);
        }
        foreach (array_keys(self::NOT_TOKENS) as $name) {
            self::assertStringContainsString('`' . $name . '`', $docs, "No doc names $name any longer, so it leaves NOT_TOKENS.");
        }
    }

    /**
     * The settings guide once named three tokens tokens.css no longer has, and the scan finds
     * each of them in that text.
     *
     * @return array<string, array{string, string}>
     */
    public static function staleTextProvider(): array
    {
        return [
            'a section card border' => ['| Section card | `--bg-elevated`, 1px `--border-color`, `--radius-xl` |', '--border-color'],
            'a row divider' => ['| Row grid | divider `--border-color-subtle` |', '--border-color-subtle'],
            'a title tile ground' => ['| Section title | a tile on `--accent-10` |', '--accent-10'],
        ];
    }

    #[DataProvider('staleTextProvider')]
    public function testTheScanCatchesATokenTheCodeLacks(string $text, string $stale): void
    {
        $named = self::tokensNamedIn($text, self::families());

        self::assertContains($stale, $named);
        self::assertArrayNotHasKey($stale, self::code());
    }

    /**
     * The backticked names in a doc whose first word starts a token family.
     *
     * @param array<string, true> $families
     * @return list<string>
     */
    private static function tokensNamedIn(string $text, array $families): array
    {
        preg_match_all('/`(' . self::NAME . ')`/', $text, $matches);
        $names = [];
        foreach (array_unique($matches[1]) as $name) {
            if (isset($families[explode('-', substr($name, 2))[0]])) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * The first word of every property a stylesheet defines, such as `border` for `--border-muted`.
     *
     * @return array<string, true>
     */
    private static function families(): array
    {
        if (self::$families === null) {
            $families = [];
            foreach (self::files(['web/assets/css'], 'css') as $file) {
                preg_match_all('/(' . self::NAME . ')\s*:/', (string) file_get_contents($file), $matches);
                foreach ($matches[1] as $name) {
                    $families[explode('-', substr($name, 2))[0]] = true;
                }
            }
            self::$families = $families;
        }

        return self::$families;
    }

    /**
     * Every `--name` the stylesheets, the scripts, `src/`, and the tools hold.
     *
     * @return array<string, true>
     */
    private static function code(): array
    {
        if (self::$code === null) {
            $code = [];
            $files = [
                ...self::files(['web/assets/css'], 'css'),
                ...self::files(['web/assets/js/app'], 'js'),
                ...self::files(['src', 'tools'], 'php'),
            ];
            foreach ($files as $file) {
                preg_match_all('/(' . self::NAME . ')(?![a-z0-9-])/', (string) file_get_contents($file), $matches);
                foreach ($matches[1] as $name) {
                    $code[$name] = true;
                }
            }
            // The task runner declares its options without their dashes, as `'file-source'`.
            preg_match_all("/new OptionSpec\\(\\s*'([a-z0-9-]+)'/", (string) file_get_contents(self::ROOT . '/src/Config/Cli/OptionSpecRegistry.php'), $options);
            foreach ($options[1] as $option) {
                $code['--' . $option] = true;
            }
            self::$code = $code;
        }

        return self::$code;
    }

    /**
     * @param list<string> $folders
     * @return list<string>
     */
    private static function files(array $folders, string $extension): array
    {
        $files = [];
        foreach ($folders as $folder) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/' . $folder, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file instanceof \SplFileInfo && $file->getExtension() === $extension) {
                    $files[] = $file->getPathname();
                }
            }
        }

        return $files;
    }
}
