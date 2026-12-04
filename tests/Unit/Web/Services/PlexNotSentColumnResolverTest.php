<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Utils\ResultHandler;
use App\Web\Models\MediaTableRow;
use App\Web\Services\PlexNotSentColumnResolver;
use Tests\Support\SeriesTextDatabaseTest;

/**
 * The Not Sent by Tabularr columns of the Plex Title, Plex Season, and Plex Episode groups name, for
 * a show, a season, and an episode, the fields Tabularr shows and does not send to Plex, with a
 * sentence for each that says why.
 */
final class PlexNotSentColumnResolverTest extends SeriesTextDatabaseTest
{
    /** TheTVDB first, so TheTVDB wins every field it holds. */
    private const array TVDB_FIRST = ['thetvdb', 'servarr', 'plex', 'themoviedb', 'nfo', 'jellyfin', 'emby', 'mediainfo'];

    private const string TITLE = 'col_plex_title_not_sent';
    private const string SEASON = 'col_plex_volume_not_sent';
    private const string EPISODE = 'col_plex_entry_not_sent';

    protected function setUp(): void
    {
        parent::setUp();
        $this->provider(1, self::TVDB, 'thetvdb', 'Some Show', 'TVDB plot', ownKey: 0);
        $this->providerEpisode(1, self::TVDB, 'thetvdb', 2, 1, 't21', 'TVDB name', '2025-01-01', 'TVDB summary 21');
        $this->match($this->entryId(1, 2, 1), 'thetvdb', 't21');
        $this->providerSeason(1, self::TVDB, 'thetvdb', 2, 'The Middle', 'TVDB season plot');
        $this->precedence = self::TVDB_FIRST;
        $this->tvdbKey = '';
        self::assertTrue($this->merge()->mergeTitles([1])->isSuccess());
    }

    /** TheTVDB's text without the user's own key is named in each column, and the tooltip says why. */
    public function testEachColumnNamesWhatIsNotSentAndWhy(): void
    {
        $episode = $this->entryId(1, 2, 1);
        $rows = $this->resolver()->resolve([self::row(1, '1', '1:2', '1:' . $episode), self::row(2, null, null, null)], [
            'file.filename', 'plex_title.not_sent', 'plex_volume.not_sent', 'plex_entry.not_sent',
        ]);

        self::assertSame('Title, Summary', $rows[0]->extra[self::TITLE]);
        self::assertSame('Season Name, Season Summary', $rows[0]->extra[self::SEASON]);
        self::assertSame('Episode Name, Episode Release Date, Episode Summary', $rows[0]->extra[self::EPISODE]);
        self::assertSame(
            "Title is not sent, because TVDB's text needs a key of your own in the TVDB connection.\n"
            . "Summary is not sent, because TVDB's text needs a key of your own in the TVDB connection.",
            $rows[0]->extra[self::TITLE . '_why'],
        );
        self::assertSame(['', '', ''], [$rows[1]->extra[self::TITLE], $rows[1]->extra[self::SEASON], $rows[1]->extra[self::EPISODE]], 'A file of no title names nothing.');

        $this->tvdbKey = 'the-users-key';
        $this->exec('UPDATE metadataprovider_titles SET own_key = 1, episodes_own_key = 1');
        $rows = $this->resolver()->resolve([self::row(1, '1', '1:2', '1:' . $episode)], ['plex_title.not_sent', 'plex_volume.not_sent', 'plex_entry.not_sent']);
        self::assertSame(['', '', '', ''], [$rows[0]->extra[self::TITLE], $rows[0]->extra[self::SEASON], $rows[0]->extra[self::EPISODE], $rows[0]->extra[self::TITLE . '_why']], 'With the key on the connection and on the fetch, all of it is sent.');
    }

    /** A page that shows none of the columns is left as it is. */
    public function testAPageWithoutTheColumnsIsLeftAlone(): void
    {
        $rows = $this->resolver()->resolve([self::row(1, '1', '1:2', '1:9')], ['file.filename']);

        self::assertSame('1', $rows[0]->extra[self::TITLE]);
        self::assertArrayNotHasKey(self::TITLE . '_why', $rows[0]->extra);
    }

    private function resolver(): PlexNotSentColumnResolver
    {
        return new PlexNotSentColumnResolver($this->texts(), new ResultHandler($this->logger));
    }

    private static function row(int $id, ?string $title, ?string $season, ?string $episode): MediaTableRow
    {
        return MediaTableRow::fromRow(['id' => $id, 'filename' => 'f' . $id . '.mkv', self::TITLE => $title, self::SEASON => $season, self::EPISODE => $episode]);
    }
}
