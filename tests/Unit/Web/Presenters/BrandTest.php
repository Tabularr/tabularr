<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\Brand;
use App\Web\Templating\AssetVersionStamp;
use PHPUnit\Framework\TestCase;

/**
 * Holds the app's logo and favicon: each brand file but the favicon is a kit file as it is, and
 * the favicon is slate on a light tab strip and paper on a dark one.
 */
final class BrandTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';

    private const string KIT = self::ROOT . '/brand/logo/kit';

    public function testEveryBrandFileIsAKitFileAsItIs(): void
    {
        $files = glob(self::ROOT . '/web/assets/img/brand/*') ?: [];
        self::assertGreaterThanOrEqual(4, count($files), 'Too few brand files were read, so this check reads none.');

        foreach ($files as $file) {
            $name = basename($file);
            if ($name === Brand::FAVICON_SVG || $name === Brand::FAVICON_PNG) {
                continue;
            }
            $kit = glob(self::KIT . '/{svg,png}/*/' . $name, GLOB_BRACE) ?: [];
            self::assertCount(1, $kit, "{$name} is not a kit file.");
            self::assertTrue(file_get_contents($file) === file_get_contents($kit[0]), "{$name} differs from the kit. Run python brand/logo/build.py.");
        }
    }

    public function testTheFaviconTurnsToPaperInADarkColorScheme(): void
    {
        $favicon = (string) file_get_contents(self::ROOT . '/web/assets/img/brand/' . Brand::FAVICON_SVG);

        self::assertStringStartsWith('<svg ', $favicon);
        self::assertStringContainsString('.ground{fill:#39424c}', $favicon, 'The favicon has lost its slate ground.');
        self::assertStringContainsString('@media (prefers-color-scheme: dark){.ground{fill:#f2f2f2}', $favicon, 'The favicon no longer turns to paper on a dark tab strip.');
        self::assertFileExists(self::ROOT . '/web/assets/img/brand/' . Brand::FAVICON_PNG);
    }

    public function testEveryPageLinksTheSameTwoFaviconFiles(): void
    {
        $html = Brand::faviconHtml(new AssetVersionStamp(self::ROOT . '/web'));

        self::assertSame(2, preg_match_all('/<link rel="icon" /', $html));
        self::assertStringContainsString(Brand::DIR . '/' . Brand::FAVICON_PNG . '?v=', $html);
        self::assertStringContainsString(Brand::DIR . '/' . Brand::FAVICON_SVG . '?v=', $html);
        self::assertStringNotContainsString('data-', $html);
    }

    public function testTheLogoIsNamedAndEveryLockupItsPlacesShowExists(): void
    {
        self::assertSame('<span class="logo brand-logo" role="img" aria-label="Tabularr"></span>', Brand::logoHtml('brand-logo'));
        self::assertSame('<span class="logo setup-match__logo" aria-hidden="true"></span>', Brand::logoHtml('setup-match__logo', named: false), 'A place that prints the name beside the logo does not say it twice.');

        $auth = (string) file_get_contents(self::ROOT . '/web/assets/css/app/auth.css');
        self::assertMatchesRegularExpression('/^\.auth-brand-logo \{\n    --logo-on-light: url\("[^"]+"\);\n    --logo-on-dark: url\("[^"]+"\);/m', $auth);
        self::assertSame(2, $this->assertBrandImagesExist($auth));

        $layout = (string) file_get_contents(self::ROOT . '/web/assets/css/app/layout.css');
        self::assertStringContainsString(".brand-logo {\n    --logo-on-light: var(--topbar-logo);\n    --logo-on-dark: var(--topbar-logo);", $layout);
    }

    /** A lockup's height is a multiple of 8 px, and nothing nudges it, so its tiles land on whole pixels. */
    public function testTheTopBarAndTheCardShowTheLockupOnWholePixels(): void
    {
        foreach (['layout.css' => 'brand-logo', 'auth.css' => 'auth-brand-logo'] as $sheet => $class) {
            $css = (string) file_get_contents(self::ROOT . '/web/assets/css/app/' . $sheet);
            preg_match('/^\.' . $class . ' \{(?<rule>[^}]*)\}/m', $css, $found);
            $rule = $found['rule'] ?? '';
            preg_match('/^    height: (?<height>\d+)px;$/m', $rule, $size);
            self::assertGreaterThan(0, (int) ($size['height'] ?? 0), "{$class} names no height.");
            self::assertSame(0, (int) ($size['height'] ?? 0) % 8, "{$class} puts its tiles between pixels.");
            self::assertStringNotContainsString('transform', $rule, "{$class} is nudged off the pixel grid.");
        }
    }

    /** light.css names the top bar's lockup for every theme that keeps it, and each one a theme names exists. */
    public function testEveryThemeNamesATopBarLockupThatExists(): void
    {
        $light = (string) file_get_contents(self::ROOT . '/web/assets/css/themes/light.css');
        self::assertMatchesRegularExpression('/^    --topbar-logo: url\("[^"]+"\);$/m', $light);

        $themes = glob(self::ROOT . '/web/assets/css/themes/*.css') ?: [];
        self::assertNotEmpty($themes);
        foreach ($themes as $theme) {
            $css = (string) file_get_contents($theme);
            self::assertSame(substr_count($css, '--topbar-logo: url('), $this->assertBrandImagesExist($css), basename($theme));
        }
    }

    /** Asserts every brand image the sheet names exists, and returns how many it names. */
    private function assertBrandImagesExist(string $css): int
    {
        preg_match_all('~url\("\.\./\.\./img/brand/([^"]+)"\)~', $css, $urls);
        foreach ($urls[1] as $file) {
            self::assertFileExists(self::ROOT . '/web/assets/img/brand/' . $file);
        }

        return count($urls[1]);
    }
}
