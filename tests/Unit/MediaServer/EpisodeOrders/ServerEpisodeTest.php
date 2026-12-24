<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\MediaServer\EpisodeOrders\ServerEpisode;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ServerEpisodeTest extends TestCase
{
    /**
     * A file is named by the number the server gives it. Jellyfin and Emby give a file they match to
     * no episode no number, so it is named by the number in its file name, and by nothing where the
     * name holds none, never S00E00.
     */
    public function testAFileTheServerGivesNoNumberIsNamedByItsFileName(): void
    {
        $numbered = new ServerEpisode('1', 1, 8, 'tmdb://8', 'An Endangered Elephant', paths: ['/tv/Berlin/Season 01/Berlin - S01E09 - An Endangered Elephant.mkv']);
        $unnumbered = new ServerEpisode('2', 0, 0, 'local://2', 'An Endangered Elephant', paths: ['/tv/Berlin/Season 01/Berlin (2023) - s01e09 - An Endangered Elephant.mkv']);
        $nameless = new ServerEpisode('3', 0, 0, 'local://3', 'Extra', paths: ['/tv/Berlin/Extras/Behind the Scenes.mkv']);

        self::assertSame('S01E08', $numbered->fileCode(), 'The server\'s number comes first.');
        self::assertSame('S01E09', $unnumbered->fileCode());
        self::assertSame('', $nameless->fileCode());
        self::assertSame('', (new ServerEpisode('4', 0, 0, 'local://4', 'Extra'))->fileCode(), 'With no path either.');
    }

    /**
     * A server reads the season of a daily series' file from its folder and gives it no episode number, so the
     * file is named by the air date in its file name, never S01E00.
     */
    #[TestWith(['Some Talk - 2020-08-21 - A Guest.mkv', '2020-08-21'])]
    #[TestWith(['Some.Talk.2020.08.21.1080p.mkv', '2020-08-21'])]
    #[TestWith(['Some Talk - 2020-13-41.mkv', ''])]
    #[TestWith(['Some Talk - S08E00 - 2020-08-21.mkv', 'S08E00'])]
    public function testADailyFileIsNamedByItsAirDate(string $name, string $code): void
    {
        self::assertSame($code, (new ServerEpisode('1', 1, 0, 'local://1', 'Episode 08-21', paths: ['/tv/Some Talk/Season 01/' . $name]))->fileCode());
    }

    /**
     * Jellyfin keeps an episode whose metadata came with an IMDb ID alone under no GUID of TMDB or
     * TheTVDB, and still shows it at its number with its title. It is the episode the order lists at
     * that number where the title agrees, or where an ID both hold agrees, so a follow-up read after
     * Set Episode Order does not warn about it (lab guest 1165, 2026-12-11: 19-2 S04E01 to S04E08,
     * "Lab Jellyfin still shows 8 files of 19-2 (2014) otherwise").
     */
    public function testAJellyfinEpisodeWithAnImdbIdAloneIsTheEpisodeTheOrderListsAtItsNumber(): void
    {
        $listed = new ServerEpisode('', 4, 1, 'tvdb://6142001', 'Swimming', '2017-08-07', ['tvdb' => ['6142001']]);
        $shown = new ServerEpisode('jf-1', 4, 1, 'local://jf-1', 'Swimming', '2017-08-07', ['imdb' => ['tt6806392']], byFile: true);

        self::assertTrue($shown->isSameAs($listed), 'The title at the same number agrees.');
        self::assertSame('Swimming', $shown->shownName(), 'The dialog names what Jellyfin shows rather than calling it not matched.');
        self::assertTrue(
            (new ServerEpisode('jf-1', 4, 1, 'local://jf-1', 'Episode 1', ids: ['imdb' => ['tt6806392']], byFile: true))->isSameAs(new ServerEpisode('', 4, 1, 'tvdb://6142001', 'Swimming', ids: ['tvdb' => ['6142001'], 'imdb' => ['tt6806392']])),
            'An IMDb ID both hold agrees, whatever the title.',
        );
        self::assertTrue(
            (new ServerEpisode('jf-1', 4, 1, 'local://jf-1', 'Episode 1', '2017-08-08', ['imdb' => ['tt6806392']], byFile: true))->isSameAs($listed),
            'A date within two days at the same number agrees where no title says otherwise.',
        );
    }

    /**
     * Emby that matched a series to nothing shows each file at the number in its file name, under
     * the file name, with no ID. The episode the order lists at that number is the one the file
     * name names (lab guest 1165, 2026-12-11: "Lab Emby still shows 8 files of 19-2 (2014) otherwise").
     */
    public function testAnEmbyEpisodeWithNoIdIsTheEpisodeItsFileNameNames(): void
    {
        $listed = new ServerEpisode('', 4, 10, 'tvdb://6142558', 'The Beginning (1)', null, ['tvdb' => ['6142558']]);
        $shown = new ServerEpisode('em-1', 4, 10, 'local://em-1', '12 Monkeys (2015) - S04E10 - [AMZN CMv2][WEBDL-1080p][EAC3 2.0][x265] - The Beginning (1) -QOQ', byFile: true);

        self::assertTrue($shown->isSameAs($listed));
        self::assertTrue(
            (new ServerEpisode('em-2', 4, 1, 'local://em-2', '19-2 (2014) - S04E01 - [AMZN CMv2][WEBDL-1080p][EAC3 2.0][x265] - Swimming -QOQ', byFile: true))->isSameAs(new ServerEpisode('', 4, 1, 'tvdb://6142001', 'Swimming')),
        );
        self::assertFalse(
            (new ServerEpisode('em-1', 4, 10, 'local://em-1', '12 Monkeys (2015) - S04E10 - The Beginning (2) -QOQ', byFile: true))->isSameAs($listed),
            'Another part of a two-part name is another episode.',
        );
    }

    /**
     * Jellyfin shows the three files of To Catch a Copper (2024) as "Episode 1" to "Episode 3" with no ID
     * and their air dates, which it has only from the provider it matched them at, so it shows each as an
     * episode, as a sync's count says too. Without a date such a title tells nothing.
     */
    public function testAnEpisodeWithAnAirDateIsOneTheServerKnows(): void
    {
        self::assertTrue((new ServerEpisode('jf-1', 1, 1, 'local://jf-1', 'Episode 1', '2024-01-29', byFile: true))->identified());
        self::assertFalse((new ServerEpisode('jf-1', 1, 1, 'local://jf-1', 'Episode 1', byFile: true))->identified());
        self::assertFalse((new ServerEpisode('p-1', 1, 1, 'local://p-1', 'Episode 1', '2024-01-29'))->identified(), 'Plex shows an episode it matched to nothing as no episode.');
    }

    /** Jellyfin shows an episode it reads from TMDB under its TVDB ID alone, which no ID of TMDB's list compares with. */
    public function testEpisodesWithIdsOfDifferentProvidersAreOneWhereTheTitleAtTheNumberAgrees(): void
    {
        $listed = new ServerEpisode('', 1, 1, 'tmdb://62', 'Serenity', '2002-12-20', ['tmdb' => ['62']]);
        $shown = static fn(int $number, string $title): ServerEpisode => new ServerEpisode('jf-1', 1, $number, 'tvdb://297999', $title, '2002-12-20', ['tvdb' => ['297999']], byFile: true);

        self::assertTrue($shown(1, 'Serenity')->isSameAs($listed));
        self::assertFalse($shown(1, 'The Train Job')->isSameAs($listed), 'A title of another episode.');
        self::assertFalse($shown(2, 'Serenity')->isSameAs($listed), 'Another number.');
        $known = new ServerEpisode('', 1, 1, 'tmdb://62', 'Serenity', '2002-12-20', ['tmdb' => ['62'], 'tvdb' => ['297991']]);
        self::assertTrue($shown(1, 'Serenity')->isSameAs($known), 'The TVDB match of the file is another episode, and the order is TMDB\'s.');
        self::assertFalse($shown(1, 'The Train Job')->isSameAs($known));
        self::assertFalse(
            new ServerEpisode('p-1', 1, 1, 'plex://episode/a', 'Serenity', '2002-12-20')->isSameAs(new ServerEpisode('', 1, 1, 'plex://episode/b', 'Serenity', '2002-12-20')),
            'Two GUIDs of Plex tell two episodes apart.',
        );
    }

    /** A file the server truly shows as another episode is never taken for the one the order lists. */
    public function testAFileTheServerShowsAsAnotherEpisodeIsNotTheListedOne(): void
    {
        $listed = new ServerEpisode('', 4, 1, 'tvdb://6142001', 'Swimming', '2017-08-07', ['tvdb' => ['6142001'], 'imdb' => ['tt6806392']]);

        self::assertFalse((new ServerEpisode('jf-1', 4, 1, 'tvdb://6142002', 'Driveby', null, ['tvdb' => ['6142002']], byFile: true))->isSameAs($listed), 'Matched to another episode.');
        self::assertFalse((new ServerEpisode('jf-1', 4, 1, 'local://jf-1', 'Driveby', '2017-08-07', ['imdb' => ['tt6806406']], byFile: true))->isSameAs($listed), 'An IMDb ID and a title of another episode.');
        self::assertFalse((new ServerEpisode('jf-1', 4, 1, 'local://jf-1', 'Driveby', '2017-08-14', byFile: true))->isSameAs($listed), 'Another title and date at the number.');
        self::assertFalse((new ServerEpisode('jf-1', 4, 1, 'local://jf-1', 'Driveby', '2017-08-07', byFile: true))->isSameAs($listed), 'A date alone is no proof where the title names another episode.');
        self::assertFalse((new ServerEpisode('jf-1', 4, 2, 'local://jf-1', 'Swimming', byFile: true))->isSameAs($listed), 'The right title at another number is not shown there.');
        $plex = new ServerEpisode('9', 4, 1, 'local://9', 'Episode 1');
        self::assertFalse($plex->isSameAs($listed), 'An episode the server matched to nothing and that says nothing is not shown right.');
        self::assertSame('Not matched', $plex->shownName());
    }
}
