<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\ProviderCredit;
use PHPUnit\Framework\TestCase;

/**
 * A provider's credit and a source's link, which views echo without escaping them again, so
 * every text either one is given has to come out escaped.
 */
final class ProviderCreditTest extends TestCase
{
    public function testASourcesLinkEscapesItsNameItsAddressAndItsTooltip(): void
    {
        $html = ProviderCredit::link('<b>Radarr</b>', 'https://example.test/?a=1&b="2"', 'It\'s "Radarr"');

        self::assertSame(
            '<a class="provider-credit-link" href="https://example.test/?a=1&amp;b=&quot;2&quot;" target="_blank" rel="noopener noreferrer"'
            . ' data-tooltip="It&#039;s &quot;Radarr&quot;">&lt;b&gt;Radarr&lt;/b&gt;</a>',
            $html,
        );
    }

    public function testALinkWithNoTooltipCarriesNoTooltip(): void
    {
        self::assertStringNotContainsString('data-tooltip', ProviderCredit::link('TMDB', 'https://www.themoviedb.org/movie/1'));
    }

    public function testACreditLinksItsMarkWhenItHasAnAddress(): void
    {
        $html = ProviderCredit::html('Metadata', 'TheTVDB', '', '', 'https://thetvdb.com');

        self::assertSame(
            '<span class="provider-credit">Metadata from <a class="provider-credit-link" href="https://thetvdb.com" target="_blank" rel="noopener noreferrer">'
            . '<span class="provider-credit-name">TheTVDB</span></a></span>',
            $html,
        );
    }

    /** A provider whose terms ask for its logo in the credit shows its square mark, named for a screen reader. */
    public function testACreditWithALogoShowsTheSquareMark(): void
    {
        self::assertSame(
            '<span class="provider-credit">Candidates from <span class="logo provider-credit-logo" data-logo="tmdb" role="img" aria-label="TMDB"></span></span>',
            ProviderCredit::html('Candidates', 'TMDB', 'tmdb'),
        );
    }
}
