<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;
use Site\Content\AppNames;
use Site\View\SiteIcons;

require_once __DIR__ . '/../../../tools/site-icons/glyphs.php';

/**
 * Holds the website's icon font to the glyphs its pages can show.
 *
 * `tools/site-icons/build.py` writes `icons.css` with a rule for each glyph and the SHA-256 of
 * the `icons.woff2` it cut, so a new page icon, task icon or group icon fails here until the
 * build has run again.
 */
final class SiteIconsTest extends TestCase
{
    private const string SITE = __DIR__ . '/../../../site';

    private const string REBUILD = 'Run python tools/site-icons/build.py and commit what it writes.';

    public function testTheStylesheetHasARuleForEveryGlyphAPageCanShowAndNoOther(): void
    {
        $css = (string) file_get_contents(self::SITE . '/' . SiteIcons::CSS);
        preg_match_all('/^\.(fa-[a-z0-9-]+)::before \{ content: "\\\\[0-9a-f]+"; \}$/m', $css, $rules);

        self::assertGreaterThan(50, count($rules[1]), 'Too few glyph rules were read from icons.css.');
        self::assertSame(site_icon_glyphs(self::SITE), $rules[1], 'The site icons are stale. ' . self::REBUILD);
    }

    public function testTheStylesheetNamesTheFontItWasCutWith(): void
    {
        $css  = (string) file_get_contents(self::SITE . '/' . SiteIcons::CSS);
        $font = self::SITE . '/' . SiteIcons::FONT;

        self::assertFileExists($font);
        self::assertStringContainsString('icons.woff2 sha256: ' . hash_file('sha256', $font) . ' */', $css, 'icons.woff2 changed after the build. ' . self::REBUILD);
        self::assertStringContainsString('src: url("icons.woff2") format("woff2")', $css);
        self::assertStringContainsString('<link rel="stylesheet" href="/assets/icons.css">', (string) file_get_contents(self::SITE . '/templates/layout.php'));
    }

    public function testTheGlyphsAreThePagesTasksGroupsAndBlockMarks(): void
    {
        $names = AppNames::fromJson((string) json_encode([
            'pages' => ['Settings.Connections' => ['label' => 'Settings → Connections', 'icon' => 'fa-plug']],
            'tasks' => ['180b9ff0' => ['label' => 'Extract Audio', 'description' => '', 'icon' => 'fa-file-audio']],
            'icons' => ['libraries-page' => 'fa-book', 'tool-viewer' => 'fa-terminal', 'options' => 'fa-sliders', 'status-success' => 'fa-circle-check', 'locked' => 'fa-lock'],
        ]));

        self::assertSame(
            ['fa-book', 'fa-circle-check', 'fa-file-audio', 'fa-layer-group', 'fa-lock', 'fa-plug', 'fa-sliders', 'fa-terminal'],
            SiteIcons::glyphs($names, ['libraries-page', 'no-such-case']),
        );
    }
}
