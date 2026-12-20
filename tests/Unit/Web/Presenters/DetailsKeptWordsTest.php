<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Web\Presenters\DetailsKeptWords;
use PHPUnit\Framework\TestCase;

/**
 * Details to Keep leads with its two choices, and the lists Detailed adds sit in a section of
 * their own, closed until a person opens it, built from the field labels so the list stays true.
 * Other Names is not in the list, because every connection stores a title's other names. Nothing
 * here speaks of database space, of which connection is read first, or of a number of days.
 */
final class DetailsKeptWordsTest extends TestCase
{
    public function testTheChoicesLeadWithStandardAndDetailedAlone(): void
    {
        $html = DetailsKeptWords::choicesHtml('thetvdb');

        self::assertStringContainsString('<span class="option-name">Standard</span> <span class="option-lines__effect">stores the same core fields as every connection, such as titles, dates, genres, ratings, and episodes.</span>', $html);
        self::assertStringContainsString('<span class="option-name">Detailed</span> <span class="option-lines__effect">also stores the lists that TVDB gives beyond what most users need.</span>', $html);
        self::assertStringContainsString('the lists that TMDB gives', DetailsKeptWords::choicesHtml('themoviedb'));
    }

    /** The connection dialog's menu says what each choice does under its name, for every provider type that offers it. */
    public function testTheDialogsMenuDescribesBothChoicesForEachProvider(): void
    {
        $options = DetailsKeptWords::optionsByType();

        self::assertSame(ConnectionTypeCatalog::detailsTypes(), array_keys($options));
        self::assertSame([
            ['value' => 'standard', 'label' => 'Standard', 'description' => 'Stores the same core fields as every connection, such as titles, dates, genres, ratings, and episodes.'],
            ['value' => 'detailed', 'label' => 'Detailed', 'description' => 'Also stores the lists that TVDB gives beyond what most users need.'],
        ], $options['thetvdb']);
        self::assertSame('Also stores the lists that TMDB gives beyond what most users need.', $options['themoviedb'][1]['description']);
    }

    public function testTheListsDetailedAddsAreClosedUntilOpenedAndLeaveOutOtherNames(): void
    {
        self::assertSame(
            'Detailed also stores the lists that TVDB gives beyond what most users need: Keywords, Companies, Ratings, Official Lists, Releases, Creators, Showrunners, Executive Producers, Hosts, Trailers, Awards, Based On, Official Site, Facebook, Instagram, X (Twitter), YouTube, Reddit, and TikTok.',
            DetailsKeptWords::addsSentence('thetvdb'),
        );
        self::assertSame(
            'Detailed also stores the lists that TMDB gives beyond what most users need: Keywords, Companies, Ratings, Releases, Creators, Facebook, Instagram, and X (Twitter).',
            DetailsKeptWords::addsSentence('themoviedb'),
        );
        $disclosure = DetailsKeptWords::addsHtml('themoviedb', 'modal-form-desc');
        self::assertStringStartsWith('<details class="reference-disclosure">', $disclosure);
        self::assertStringNotContainsString(' open', $disclosure);
        self::assertStringContainsString('<summary>What Detailed Adds</summary>', $disclosure);
        self::assertStringContainsString('<p class="modal-form-desc">Detailed also stores', $disclosure);
    }

    public function testTheDialogSaysOnlyWhatTurningItOnOrOffDoes(): void
    {
        self::assertSame(
            'Choosing Detailed later fills in the details in the background, and choosing Standard again deletes them.',
            DetailsKeptWords::LATER,
        );
        $words = DetailsKeptWords::choicesHtml('thetvdb') . DetailsKeptWords::addsHtml('thetvdb', 'modal-form-desc') . DetailsKeptWords::LATER;
        foreach (['database space', 'added first', 'Last Fetched', 'Other Names'] as $gone) {
            self::assertStringNotContainsString($gone, $words);
        }
    }
}
