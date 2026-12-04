<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\ServiceIconCatalog;
use App\Web\Presenters\ServiceMark;
use PHPUnit\Framework\TestCase;

/**
 * The brand mark draws a logo for a service that ships one and a letter tile for one
 * that does not, at either size, and the Connections table and the tag mappings read
 * the same answer.
 */
final class ServiceMarkTest extends TestCase
{
    public function testAServiceWithALogoDrawsTheImage(): void
    {
        $html = ServiceMark::html('Sonarr');

        self::assertStringContainsString('<span class="settings-mark" aria-hidden="true">', $html);
        self::assertStringContainsString('data-logo="sonarr"', $html);
        self::assertStringNotContainsString('settings-mark--letter', $html);
    }

    public function testMissingArtworkDrawsALetterTile(): void
    {
        $html = ServiceMark::html('unknown');

        self::assertStringContainsString('<span class="settings-mark settings-mark--letter" aria-hidden="true">', $html);
        self::assertStringContainsString('>U</span>', $html);
        self::assertStringNotContainsString('data-logo=', $html);
    }

    public function testARegisteredServiceUsesArtworkWhenItArrives(): void
    {
        foreach (['lidarr', 'tdarr', 'bazarr'] as $service) {
            $html = ServiceMark::html($service);
            if (ServiceIconCatalog::hasLogo($service)) {
                self::assertStringContainsString('data-logo="' . ServiceIconCatalog::logo($service) . '"', $html);
            } else {
                self::assertStringContainsString('settings-mark--letter', $html);
                self::assertStringNotContainsString('data-logo=', $html);
            }
        }
    }

    public function testTheSmallSizeAddsItsModifierToEitherShape(): void
    {
        self::assertStringContainsString('class="settings-mark settings-mark--sm"', ServiceMark::html('plex', 'sm'));
        self::assertStringContainsString('settings-mark--sm', ServiceMark::html('tdarr', 'sm'));
    }

    /** A type from an untrusted row cannot break out of the letter or the image path. */
    public function testTheTypeIsEscaped(): void
    {
        $html = ServiceMark::html('<script>');

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('>&lt;</span>', $html);
    }

    public function testMixedCaseAndWhitespaceResolveToTheSameArtwork(): void
    {
        self::assertSame(ServiceMark::html('sonarr'), ServiceMark::html(' SoNaRr '));
        self::assertSame('<span class="settings-mark settings-mark--letter settings-mark--sm" aria-hidden="true">U</span>', ServiceMark::html('unknown', 'sm'));
    }
}
