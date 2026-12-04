<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\ServiceIconCatalog;
use App\Kernel\Definitions\CoreDefinitions;
use App\Web\Config\DetailPanelLink;
use App\Web\Presenters\Logo;
use PHPUnit\Framework\TestCase;

/**
 * A logo is a key, three files, a rule in logo.css and two color tokens, and each part names
 * the others by the key, so a logo missing any of them draws nothing or the wrong file.
 */
final class LogoTest extends TestCase
{
    private const array VARIANTS = ['', '-on-dark', '-mono'];

    public function testEveryKeyHasItsThreeFilesAndEveryFileAKey(): void
    {
        $directory = self::web() . '/assets/img/logos';
        $expected = [];
        foreach (Logo::keys() as $key) {
            foreach (in_array($key, Logo::PUBLISHER_FILE_ONLY_KEYS, true) ? [''] : self::VARIANTS as $variant) {
                $expected[] = $key . $variant . '.svg';
            }
        }
        $files = array_map('basename', glob($directory . '/*.svg') ?: []);
        sort($expected);
        sort($files);

        self::assertSame($expected, $files);
    }

    public function testLogoCssDrawsEveryKeyFromItsOwnFiles(): void
    {
        $css = (string) file_get_contents(self::web() . '/assets/css/app/logo.css');
        preg_match_all('/\.logo\[data-logo="([a-z][a-z-]*)"\] \{([^}]*)\}/', $css, $rules, PREG_SET_ORDER);
        $drawn = [];
        foreach ($rules as [, $key, $body]) {
            $drawn[] = $key;
            if (in_array($key, Logo::PUBLISHER_FILE_ONLY_KEYS, true)) {
                self::assertStringContainsString('--logo-on-light: url("../../img/logos/' . $key . '.svg");', $body, $key);
                self::assertStringContainsString('--logo-on-dark: url("../../img/logos/' . $key . '.svg");', $body, $key);
                self::assertStringNotContainsString('--logo-mono', $body, $key);
                continue;
            }
            foreach (['--logo-on-light' => '', '--logo-on-dark' => '-on-dark', '--logo-mono' => '-mono'] as $property => $variant) {
                self::assertStringContainsString($property . ': url("../../img/logos/' . $key . $variant . '.svg");', $body, $key);
            }
        }

        self::assertSame(Logo::keys(), $drawn);
    }

    /** A logo whose publisher forbids a changed mark draws the publisher's file in place of the silhouette. */
    public function testAPublisherFileOnlyLogoDrawsItsFileWhereTheSilhouetteWouldShow(): void
    {
        $css = (string) file_get_contents(self::web() . '/assets/css/app/logo.css');
        foreach (Logo::PUBLISHER_FILE_ONLY_KEYS as $key) {
            self::assertTrue(Logo::exists($key), $key);
            $rule = '.logo--mono[data-logo="' . $key . '"]::before {';
            self::assertStringContainsString($rule, $css, $key);
            $body = substr($css, (int) strpos($css, $rule), 200);
            self::assertStringContainsString('background: var(--logo-on-light)', $body, $key);
            self::assertStringContainsString('mask: none;', $body, $key);
        }
    }

    public function testEveryKeyHasItsBrandColorAndGround(): void
    {
        $tokens = (string) file_get_contents(self::web() . '/assets/css/app/tokens.css');
        foreach (Logo::keys() as $key) {
            self::assertMatchesRegularExpression('/^\s+--' . $key . ': oklch\(/m', $tokens, $key);
            self::assertMatchesRegularExpression('/^\s+--' . $key . '-bg: oklch\(/m', $tokens, $key);
        }
    }

    public function testEveryServiceAndSiteNamesALogo(): void
    {
        foreach (ServiceIconCatalog::all() as $service => $icon) {
            self::assertTrue(Logo::exists($icon['logo']), $service);
        }
        foreach (DetailPanelLink::cases() as $link) {
            self::assertTrue(Logo::exists($link->logo()), $link->label());
        }
    }

    /** A notification service's logo shows only while a target type names it. */
    public function testEveryNotificationServiceLogoIsATargetTypesAndEveryTypesLogoExists(): void
    {
        $named = [];
        foreach (CoreDefinitions::NOTIFICATION_TARGET_MODULES as $module) {
            foreach ($module::descriptors() as $descriptor) {
                if ($descriptor->logo !== '') {
                    self::assertTrue(Logo::exists($descriptor->logo), $descriptor->kind);
                    $named[] = $descriptor->logo;
                }
            }
        }
        sort($named);

        self::assertSame(Logo::NOTIFICATION_SERVICE_KEYS, $named);
    }

    public function testTheMarkupNamesTheLogoOrHidesItAndDrawsNothingForAnUnknownKey(): void
    {
        self::assertSame('<span class="logo" data-logo="plex" aria-hidden="true"></span>', Logo::html('plex'));
        self::assertSame(
            '<span class="logo logo--mono settings-mark__logo" data-logo="imdb" role="img" aria-label="IMDb &amp; Co"></span>',
            Logo::html('imdb', 'IMDb & Co', 'settings-mark__logo', mono: true),
        );
        self::assertSame('', Logo::html('nothing'));
        self::assertSame('', Logo::html(''));
    }

    private static function web(): string
    {
        return dirname(__DIR__, 4) . '/web';
    }
}
