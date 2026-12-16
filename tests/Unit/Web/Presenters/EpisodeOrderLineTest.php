<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\MetadataProvider\EpisodeOrders\EpisodeOrderFit;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderScore;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\Web\Presenters\EpisodeOrderLine;
use PHPUnit\Framework\TestCase;

/** What an order's line says of how the files fit it, on the Order tab, Metadata Matches, and Compare Episodes. */
final class EpisodeOrderLineTest extends TestCase
{
    public function testEveryFileAtItsNumberAndSureFits(): void
    {
        self::assertSame('All 12 at the same episode number', self::line(new EpisodeOrderScore(12, 0, 0, 0, true))->sentence());
        self::assertSame('The one episode is at the same episode number', self::line(new EpisodeOrderScore(1, 0, 0, 0, true))->sentence());
    }

    /**
     * OWNER-COMPARE-THEN-SET item 3: a review at its own number is at the same episode number, as the
     * counts Metadata Matches stores count it, so the card and Compare Episodes give one count, and
     * the sentence says how many of those are still to review, so it agrees with the rows that say
     * Needs Review. Compare Episodes said 142 of 144 where the card said 143 of 144.
     */
    public function testAReviewAtItsNumberIsCountedAtTheSameNumberAndSaidToReview(): void
    {
        $line = self::line(new EpisodeOrderScore(12, 0, 0, 0, true, 2));

        self::assertSame('All 12 at the same episode number, 2 to review', $line->sentence());
        self::assertSame('143 of 144 at the same episode number, 1 at another number, 1 to review', self::line(new EpisodeOrderScore(143, 1, 0, 0, true, 1))->sentence());
        self::assertSame(
            [[EpisodeOrderFit::Same, 10, '10 same'], [EpisodeOrderFit::Review, 2, '2 to review']],
            array_map(static fn(array $part): array => [$part['fit'], $part['files'], $part['text']], $line->parts()),
        );
    }

    /**
     * Claims audit 2026-12-12, finding 2: an order has every file at its own number only where no
     * file of it waits for a person, as EpisodeOrderScore::fits() and docs/METADATA_PROVIDERS.md
     * "How the files fit an order" say, at its own number or not, and where the stored counts do not
     * keep the reviews at their number apart, the series' files to review of the provider tell.
     */
    public function testAnOrderWithFilesStillToReviewDoesNotMatchEveryFile(): void
    {
        $control = new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired', [], new EpisodeOrderScore(10, 0, 0, 0, null), true);
        self::assertTrue($control->fitsEvery(), 'The control: ten files at their own numbers fit.');

        $line = new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired', [], new EpisodeOrderScore(8, 0, 2, 0, null), true);
        self::assertFalse((new EpisodeOrderScore(8, 0, 2, 0, null))->fits(), 'EpisodeOrderScore itself says the order does not fit.');
        self::assertFalse($line->fitsEvery(), 'Two of the ten files are for a person to say, so nobody knows every file has its own episode number.');
        self::assertTrue($line->fitsOnceChecked() && $line->waitsForAPerson(), 'Once they are checked where their matches put them, every file is at its own number.');

        self::assertFalse(self::line(new EpisodeOrderScore(10, 0, 0, 0, null, 2))->fitsEvery(), 'Two files to review stand at their own numbers.');
        self::assertFalse($control->withSeriesToReview(3)->fitsEvery(), 'The stored counts keep no review at its number, and the provider still has three files to review.');
        self::assertTrue($control->withSeriesToReview(0)->fitsEvery());
    }

    public function testAnOrderThatDoesNotFitCountsItsReviewsAtTheirNumberApart(): void
    {
        $line = self::line(new EpisodeOrderScore(8, 2, 1, 1, false, 1));

        self::assertSame('8 of 12 at the same episode number, 2 at another number, 1 to review', $line->sentence());
        self::assertSame([7, 2, 2, 1], array_column($line->parts(), 'files'));
    }

    /** The files at another number that the order lists among its specials are said apart, and form a part of their own. */
    public function testTheFilesAtAnotherNumberSayHowManyAreSpecials(): void
    {
        $line = self::line(new EpisodeOrderScore(18, 4, 0, 0, false, specials: 1));

        self::assertSame('18 of 22 at the same episode number, 4 at another number, 1 of them a special', $line->sentence());
        self::assertSame(['18 same', '3 different', '1 special'], array_column($line->parts(), 'text'));
        self::assertSame('20 of 22 at the same episode number, 2 at another number, both of them specials', self::line(new EpisodeOrderScore(20, 2, 0, 0, false, specials: 2))->sentence());
        self::assertSame('21 of 22 at the same episode number, 1 at another number, which is a special', self::line(new EpisodeOrderScore(21, 1, 0, 0, false, specials: 1))->sentence());
        self::assertSame('19 of 22 at the same episode number, 3 at another number, all of them specials', self::line(new EpisodeOrderScore(19, 3, 0, 0, false, specials: 3))->sentence());
        self::assertSame('17 of 22 at the same episode number, 5 at another number, 2 of them specials', self::line(new EpisodeOrderScore(17, 5, 0, 0, false, specials: 2))->sentence());
    }

    private static function line(EpisodeOrderScore $score): EpisodeOrderLine
    {
        return new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired:', [1 => 12], $score, true);
    }

    /**
     * The order Set in Plex in the panel of a card's order opens Set Episode Order with, as Plex names it: TMDB's own
     * seasons, a TMDB episode group by its id, or one of TheTVDB's three orders. An order Plex has
     * no name for opens nothing.
     */
    public function testEachOrderNamesThePlexOrderThatSetsIt(): void
    {
        $wish = static fn(string $value, ExternalIdScheme $scheme): string => (new EpisodeOrderLine('x', 'X', 'Label', $value, [], null, false))->plexWish($scheme);

        self::assertSame('order:tmdbAiring', $wish('aired:', ExternalIdScheme::Tmdb));
        self::assertSame('order:tmdbGroup-5eb730', $wish('alternate:5eb730', ExternalIdScheme::Tmdb));
        self::assertSame('order:tmdbGroup-61c0f2', $wish('dvd:61c0f2', ExternalIdScheme::Tmdb), 'An episode group of any kind is set by its id.');
        self::assertSame('', $wish('dvd:', ExternalIdScheme::Tmdb), 'TMDB has no DVD order of its own.');
        self::assertSame('order:tvdbAiring', $wish('aired:', ExternalIdScheme::Tvdb));
        self::assertSame('order:tvdbDvd', $wish('dvd:', ExternalIdScheme::Tvdb));
        self::assertSame('order:tvdbAbsolute', $wish('absolute:', ExternalIdScheme::Tvdb));
        self::assertSame('', $wish('alternate:Netflix', ExternalIdScheme::Tvdb), 'Plex names no alternate of TheTVDB.');
        self::assertSame('', $wish('aired:', ExternalIdScheme::Imdb));
    }
}
