<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\NameMark;
use App\Web\Presenters\MatchesNote;
use PHPUnit\Framework\TestCase;

/**
 * The notes of Episode Matching speak of both metadata providers, because Episode Matching compares
 * the orders of TMDB and of TVDB and needs only one of them turned on.
 */
final class MatchesNoteTest extends TestCase
{
    public function testEpisodeMatchingNeedsEitherProviderAndSaysSo(): void
    {
        $note = MatchesNote::EpisodesNeedTmdb;

        self::assertSame(
            '<span class="option-name">Episode Matching</span> needs TMDB or TVDB, and both are turned off.',
            $note->matchesNoteHtml(),
        );
        self::assertSame(NameMark::fromStars('Turn on TMDB or TVDB on the *Connections* page of *Settings*'), $note->linkText());
    }

    public function testWithoutAMediaServerEpisodeMatchingComparesTheOrdersOfBothProviders(): void
    {
        self::assertSame(
            'Without a media server, <span class="option-name">Episode Matching</span> compares your files with the episode orders of TMDB and TVDB, and it cannot check which episode a media server shows for each file.',
            MatchesNote::EpisodesWithoutServer->matchesNoteHtml(),
        );
    }

    /**
     * A link that turns a provider on names the provider after "Turn on", so its "on" does not stand
     * beside the "on" of "on the Connections page".
     */
    public function testNoLinkSaysOnTwiceInARow(): void
    {
        foreach (MatchesNote::cases() as $note) {
            self::assertStringNotContainsString(' on on ', $note->linkText(), $note->name);
        }
        self::assertSame(NameMark::fromStars('Turn on TMDB on the *Connections* page of *Settings*'), MatchesNote::TmdbOff->linkText());
        self::assertSame(NameMark::fromStars('Turn on TMDB and TVDB on the *Connections* page of *Settings*'), MatchesNote::CompareNeedsBoth->linkText());
    }
}
