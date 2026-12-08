<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\ProviderMark;
use PHPUnit\Framework\TestCase;

/**
 * The heading of a column of Metadata Matches that names a provider shows each provider's square
 * mark alike, so no provider looks favored, in the file for the theme and named for a screen
 * reader. A provider with no logo keeps its name in text.
 *
 * Mirrors: src/Web/Presenters/ProviderMark.php
 */
final class ProviderMarkTest extends TestCase
{
    public function testTmdbShowsItsSquareMarkAsTheTvdbDoes(): void
    {
        self::assertSame(
            '<span class="logo pm-details-mark" data-logo="tmdb" role="img" aria-label="TMDB"></span>',
            ProviderMark::html('themoviedb'),
        );
    }

    public function testTheTvdbShowsItsOwnMarkNamedForAScreenReader(): void
    {
        self::assertSame(
            '<span class="logo pm-details-mark" data-logo="tvdb" role="img" aria-label="TVDB"></span>',
            ProviderMark::html('thetvdb'),
        );
    }

    public function testAProviderWithNoMarkKeepsItsNameInText(): void
    {
        self::assertSame('Some &amp; Site', ProviderMark::html('Some & Site'));
    }
}
