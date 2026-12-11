<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\ReadsFolders;

/**
 * No text the app shows puts a middle dot between two parts, because a dot joins the parts it
 * stands between while a space sets them apart.
 *
 * Parts that are separate elements on a line stand in a `parts` line, which sets them apart by
 * one gap, and parts inside one text, such as a tooltip, a menu item, a log line, or a toast,
 * become words. docs/STYLE_GUIDELINES.md "Parts of a line" states the rule. The test reads the
 * PHP under src, the scripts, and the stylesheets, and the website's PHP, templates, pages, script,
 * and stylesheet and the preset website's PHP and templates, which separate parts with a dash, for
 * a middle dot in any of its spellings, the
 * character itself, `&middot;`, `&#183;`, `&#xB7;`, `·`, `\u{00B7}`, and a stylesheet's
 * `\00B7`, and the few that are not a separator are named below with why.
 */
#[ReadsFolders('src', 'web/assets/js/app', 'web/assets/css/app', 'site/src', 'site/templates', 'site/content', 'site/public/assets', 'presets/src', 'presets/templates')]
final class NoMiddleDotSeparatorsTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';

    /** Every spelling of U+00B7 in a source file. */
    private const string DOT = '/\x{00B7}|&middot;|&#183;|&#x0*[bB]7;|\\\\u0*[bB]7\b|\\\\u\{0*[bB]7\}|\\\\0*[bB]7\b|\\\\x\{0*[bB]7\}/u';

    /**
     * The middle dots that separate nothing, each keyed by its file and a text of its line.
     *
     * @var array<string, string>
     */
    private const array ALLOWED = [
        'src/Tasks/TrackEdit/TitleFormat/TrackTitleTemplate.php preg_replace(' => 'A track title template trims the separators a person typed at its ends, a middle dot among them.',
        'web/assets/js/app/title-template.js out.replace(' => 'The preview of a track title template trims the same separators as TrackTitleTemplate.',
        'src/Web/Query/TitleSetMaterializer.php LEADING_PUNCTUATION' => 'A title that starts with a middle dot sorts by the letter after it, as it does after any other punctuation.',
        'web/assets/js/app/utf-symbols.js glyph:' => 'The symbol picker offers the middle dot as a character a person can type into a name.',
        'web/assets/js/app/bulk-rename.js mark.textContent' => 'Bulk Rename marks an unchanged row with one dot in its mark column, a mark on its own and not between two parts.',
    ];

    #[Test]
    public function noMiddleDotStandsBetweenTwoParts(): void
    {
        $used = [];
        $found = [];
        foreach (self::files() as $relative => $source) {
            foreach (explode("\n", $source) as $index => $line) {
                if (preg_match(self::DOT, $line) !== 1) {
                    continue;
                }
                $key = self::allowedKey($relative, $line);
                if ($key !== null) {
                    $used[$key] = true;
                    continue;
                }
                $found[] = $relative . ':' . ($index + 1) . ' ' . trim($line);
            }
        }

        self::assertSame([], $found, 'Set parts apart by a `parts` line or by words, as docs/STYLE_GUIDELINES.md "Parts of a line" says, rather than by a middle dot.');
        self::assertSame([], array_values(array_diff(array_keys(self::ALLOWED), array_keys($used))), 'These allowed middle dots are gone, so remove them from ALLOWED.');
    }

    #[Test]
    public function theGuardReadsEverySpellingOfTheDot(): void
    {
        foreach (["'a · b'", 'a &middot; b', 'a &#183; b', 'a &#xB7; b', '"a \u00b7 b"', '"a \u{00B7} b"', 'content: "\00B7";', '/[\x{00B7}]/u'] as $line) {
            self::assertSame(1, preg_match(self::DOT, $line), $line);
        }
        foreach (['a, b', 'gap: var(--space-6);', 'x \u00b9 y', 'x \u{2070} y'] as $line) {
            self::assertSame(0, preg_match(self::DOT, $line), $line);
        }
    }

    private static function allowedKey(string $relative, string $line): ?string
    {
        foreach (array_keys(self::ALLOWED) as $key) {
            [$file, $text] = explode(' ', $key, 2);
            if ($file === $relative && str_contains($line, $text)) {
                return $key;
            }
        }

        return null;
    }

    /** @return array<string, string> Each file's source, keyed by its path from the repository's root. */
    private static function files(): array
    {
        $files = [];
        $root = str_replace('\\', '/', (string) realpath(self::ROOT)) . '/';
        $folders = [
            'src' => ['php'],
            'web/assets/js/app' => ['js'],
            'web/assets/css/app' => ['css'],
            'site/src' => ['php'],
            'site/templates' => ['php'],
            'site/content' => ['md'],
            'site/public/assets' => ['css', 'js'],
            'presets/src' => ['php'],
            'presets/templates' => ['php'],
        ];
        foreach ($folders as $folder => $extensions) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . $folder, FilesystemIterator::SKIP_DOTS)) as $file) {
                if (!$file instanceof SplFileInfo || !in_array($file->getExtension(), $extensions, true)) {
                    continue;
                }
                $path = str_replace('\\', '/', $file->getPathname());
                $files[substr($path, strlen($root))] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($files);

        return $files;
    }
}
