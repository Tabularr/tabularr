<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\ProviderMark;
use PHPUnit\Framework\TestCase;

/**
 * The heading of a column of Metadata Matches that names a provider shows each provider's mark
 * alike, so no provider looks favored: TMDB the attribution logo its terms require, and a provider
 * with a logo of its own that logo, in the file for the theme, named for a screen reader. A
 * provider with neither keeps its name in text.
 *
 * Mirrors: src/Web/Presenters/ProviderMark.php
 */
final class ProviderMarkTest extends TestCase
{
    public function testTmdbKeepsTheAttributionLogoItsTermsRequire(): void
    {
        self::assertSame(
            '<img class="pm-details-logo" src="/assets/img/tmdb-attribution.svg" alt="TMDB">',
            ProviderMark::html('themoviedb'),
        );
    }

    public function testTheTvdbShowsItsOwnMarkNamedForAScreenReader(): void
    {
        self::assertSame(
            '<span class="logo pm-details-logo pm-details-mark" data-logo="tvdb" role="img" aria-label="TVDB"></span>',
            ProviderMark::html('thetvdb'),
        );
    }

    public function testAProviderWithNoMarkKeepsItsNameInText(): void
    {
        self::assertSame('Some &amp; Site', ProviderMark::html('Some & Site'));
    }
}
