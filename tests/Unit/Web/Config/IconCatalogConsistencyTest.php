<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Web\Config\Icon;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../../tools/generate-icons-js.php';
require_once __DIR__ . '/../../../../tools/generate-font-awesome-solid-catalog.php';

/**
 * The catalog is only worth having if it is the *whole* truth about the glyphs it claims.
 *
 * {@see Icon} removes the drift between two call sites that draw the same action, but it
 * cannot by itself stop the next one being typed by hand. Which reproduces the original
 * bug exactly. So this gate closes both directions:
 *
 *  - the JS copy is regenerated from the enum and byte-compared, so the browser-side map
 *    can never fall behind the authority (a copy-vs-copy check would let both drift together;
 *    this one is asymmetric, against the enum);
 *  - raw glyphs are banned everywhere the app renders them, so a cataloged icon has
 *    exactly one spelling. Adding a case therefore *requires* migrating every existing
 *    occurrence of its glyph in the same commit. The ratchet that lets the catalog grow
 *    key-by-key without ever becoming a half-authority.
 *
 * The scan deliberately covers comments too: a docblock that names a glyph goes stale the
 * same way code does, and rewording it costs a line.
 *
 * This is a PHPUnit test rather than a PHPStan rule because most icon literals live inside
 * the HTML text segments of view files, inside JS, and inside CSS. None of which PHPStan
 * parses. One grep-shaped gate covers all three uniformly.
 */
final class IconCatalogConsistencyTest extends TestCase
{
    private const string REPO_ROOT = __DIR__ . '/../../../..';

    /** Directory to file extension. The tree where icons are actually rendered. */
    private const array SCAN_ROOTS = [
        'src/Web'               => 'php',
        'web/assets/js/app'     => 'js',
        'web/assets/css'        => 'css',
    ];

    /**
     * Files that legitimately spell a cataloged glyph out.
     *
     * `Icon.php` is the authority itself; `icons.js` is its generated delivery.
     */
    private const array EXEMPT_FILES = [
        'src/Web/Config/Icon.php',
        'web/assets/js/app/font-awesome-icons.js',
        'web/assets/js/app/font-awesome-solid-catalog.js',
        'web/assets/js/app/icons.js',
    ];

    /**
     * Sites that legitimately spell out a glyph this catalog also owns, because the glyph
     * there belongs to a *different* authority.
     *
     * Entries are `path => list of glyphs`; anything not listed is a real violation. Each
     * one is a recorded coupling rather than a silent failure. Narrow by design, so an
     * unrelated glyph appearing in the same file is still caught.
     *
     *  - `table.css` colors the file-type icons produced by the extension map in
     *    `App\Config\SettingsRegistry`. Re-keying those rules on a semantic class means
     *    changing what the extension map emits, which is separate work.
     *  - `automatic-icons.js` shows samples of those same file-type icons, as the File Name
     *    column draws them for an extension, so its `fa-image` is the extension map's.
     *  - `MediaRowPresenter::resolveIconSpec()` fills the *file-icon slot* from the
     *    extension map, so `fa-file` is out of scope. `table.css` then colors what that slot
     *    emits.
     *  - `ApiTokenService::SCOPE_GROUPS` is a public constant data catalog. PHP constant
     *    expressions cannot call `Icon::glyph()`, so its task glyph stays with that catalog.
     *
     * @var array<string, list<string>>
     */
    private const array EXEMPT_GLYPH_SITES = [
        'web/assets/css/app/table.css' => [
            'fa-file-lines',
            'fa-closed-captioning',
            'fa-image',
        ],
        'web/assets/js/app/automatic-icons.js' => [
            'fa-image',
        ],
        'src/Auth/ApiTokenService.php' => [
            'fa-bolt',
        ],
    ];

    /**
     * Floors, so a gate that silently stops scanning cannot report clean.
     *
     * If the tree really shrinks below these, that is the thing to look at. Not these
     * numbers. Current counts at the time of writing: 288 PHP, 96 JS, 53 CSS.
     */
    private const array MIN_FILES = ['php' => 150, 'js' => 35, 'css' => 20];

    /** A catalog that lost its cases would make the glyph ban vacuous. */
    private const int MIN_CASES = 6;

    public function testGeneratedJavaScriptMatchesTheEnum(): void
    {
        $generated = icons_js_source();
        $onDisk    = file_get_contents(self::REPO_ROOT . '/web/assets/js/app/icons.js');

        self::assertNotFalse($onDisk, 'web/assets/js/app/icons.js is missing.');
        self::assertSame(
            $generated,
            $onDisk,
            "web/assets/js/app/icons.js is out of date with App\\Web\\Config\\Icon.\n"
            . "Regenerate it and commit the result in the same commit:\n\n"
            . "    php tools/generate-icons-js.php\n",
        );
    }

    public function testGeneratedJavaScriptUsesLfEndingsAndNoBom(): void
    {
        $onDisk = (string) file_get_contents(self::REPO_ROOT . '/web/assets/js/app/icons.js');

        self::assertStringNotContainsString("\r", $onDisk, 'icons.js must use LF line endings.');
        self::assertStringStartsNotWith("\xEF\xBB\xBF", $onDisk, 'icons.js must not carry a BOM.');
    }

    public function testGeneratedFontAwesomeSolidCatalogMatchesBundledAssets(): void
    {
        $generated = font_awesome_solid_catalog_source();
        $path = self::REPO_ROOT . '/web/assets/js/app/font-awesome-solid-catalog.js';
        $onDisk = file_get_contents($path);

        self::assertNotFalse($onDisk, 'font-awesome-solid-catalog.js is missing.');
        self::assertSame(
            $generated,
            $onDisk,
            "The Font Awesome solid picker catalog is stale.\n"
            . "Regenerate it with: php tools/generate-font-awesome-solid-catalog.php\n",
        );
        self::assertStringNotContainsString("\r", $onDisk, 'The generated catalog must use LF endings.');
        self::assertStringStartsNotWith("\xEF\xBB\xBF", $onDisk, 'The generated catalog must not carry a BOM.');
        self::assertSame(1_389, substr_count($onDisk, '"name":'), 'The solid glyph catalog changed unexpectedly.');
        self::assertSame(1_950, substr_count($onDisk, '"fa-'), 'The solid class and alias count changed unexpectedly.');
    }

    public function testCatalogIsNotEmpty(): void
    {
        self::assertGreaterThanOrEqual(
            self::MIN_CASES,
            count(Icon::cases()),
            'The icon catalog lost cases — the raw-glyph ban below is only as wide as this list.',
        );
    }

    public function testNoRawCatalogGlyphsAnywhereTheAppRendersIcons(): void
    {
        /** @var array<string, list<string>> $caseNamesByGlyph */
        $caseNamesByGlyph = [];
        foreach (Icon::cases() as $case) {
            $caseNamesByGlyph[$case->glyph()][] = 'Icon::' . $case->name;
        }

        $violations = [];
        $scanned    = ['php' => 0, 'js' => 0, 'css' => 0];

        foreach (self::SCAN_ROOTS as $relativeRoot => $extension) {
            foreach ($this->filesUnder($relativeRoot, $extension) as $relativePath => $absolutePath) {
                if (in_array($relativePath, self::EXEMPT_FILES, true)) {
                    continue;
                }

                $scanned[$extension]++;
                $allowed = self::EXEMPT_GLYPH_SITES[$relativePath] ?? [];
                $lines   = explode("\n", (string) file_get_contents($absolutePath));

                foreach ($lines as $index => $line) {
                    preg_match_all('/fa-[a-z0-9][a-z0-9-]*/', $line, $matches);

                    foreach ($matches[0] as $token) {
                        $glyph = rtrim($token, '-');

                        if (!isset($caseNamesByGlyph[$glyph]) || in_array($glyph, $allowed, true)) {
                            continue;
                        }

                        $violations[] = sprintf(
                            '%s:%d  %s  → use %s',
                            $relativePath,
                            $index + 1,
                            $glyph,
                            implode(' or ', $caseNamesByGlyph[$glyph]),
                        );
                    }
                }
            }
        }

        foreach (self::MIN_FILES as $extension => $floor) {
            self::assertGreaterThanOrEqual(
                $floor,
                $scanned[$extension],
                "Only {$scanned[$extension]} .{$extension} files were scanned (expected at least {$floor}). "
                . 'The gate is broken, not the tree clean.',
            );
        }

        self::assertSame(
            [],
            $violations,
            "Raw FontAwesome glyphs found for icons the catalog owns.\n"
            . "Each one must go through App\\Web\\Config\\Icon — in PHP via ->classes(), ->glyph() or\n"
            . "->html(), in JS via iconClasses()/iconGlyph()/iconHtml() from \"app/icons\".\n"
            . "If a site means something the catalog has no case for, add the case; do not reuse a\n"
            . "case because its glyph happens to match.\n\n"
            . implode("\n", $violations) . "\n",
        );
    }

    /**
     * @return array<string, string> Repo-relative path → absolute path.
     */
    private function filesUnder(string $relativeRoot, string $extension): array
    {
        $root = realpath(self::REPO_ROOT . '/' . $relativeRoot);
        self::assertIsString($root, "Scan root {$relativeRoot} does not exist.");

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
        );

        $found = [];
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== $extension) {
                continue;
            }

            $absolute = $file->getPathname();
            $relative = $relativeRoot . '/' . str_replace(
                '\\',
                '/',
                substr($absolute, strlen($root) + 1),
            );

            $found[$relative] = $absolute;
        }

        ksort($found);

        return $found;
    }
}
