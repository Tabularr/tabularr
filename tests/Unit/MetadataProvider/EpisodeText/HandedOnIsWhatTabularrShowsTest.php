<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\EpisodeText;

use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\MetadataProvider\EpisodeText\EpisodeText;
use App\MetadataProvider\EpisodeText\LeftOut;
use App\MetadataProvider\EpisodeText\SeriesKey;
use App\MetadataProvider\EpisodeText\SeriesText;
use Tests\Support\SeriesTextDatabaseTest;

/**
 * What Tabularr hands to Plex is, field by field, what the merge stored and the Media page shows,
 * from Sonarr, Radarr, Plex, TMDB, and TheTVDB alike, except a field the rule keeps out and names.
 *
 * Each test runs the real merge over the staged rows, then reads the stored values back and compares
 * every field of the show or the movie, of each season, and of each episode with the answer.
 */
final class HandedOnIsWhatTabularrShowsTest extends SeriesTextDatabaseTest
{
    private const int SONARR = 1;
    private const int PLEX = 2;
    private const int RADARR = 5;

    /** TheTVDB first, then Sonarr, Plex, and TMDB, so TheTVDB wins every field it holds. */
    private const array TVDB_FIRST = ['thetvdb', 'servarr', 'plex', 'themoviedb', 'nfo', 'jellyfin', 'emby', 'mediainfo'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr'), (2, 'plex-2', 'Plex', 'plex'), (5, 'radarr-5', 'Radarr', 'radarr')");
        $this->provider(1, self::TVDB, 'thetvdb', 'Some Show', 'TVDB plot', ownKey: 0);
        $this->exec("UPDATE metadataprovider_titles SET tagline = 'TVDB tagline', genres_json = '[\"Drama\",\"Comedy\"]' WHERE service = 'thetvdb'");
        $this->managerTitle(1, self::SONARR, 'sonarr', ['title' => ' Some Show ', 'summary_id' => $this->sharedText('Sonarr plot'), 'genres_json' => '["Comedy","Drama"]', 'certification' => 'TV-14']);
        $this->serverTitle(1, ['studio' => 'Plex Studio']);
        $this->providerEpisode(1, self::TVDB, 'thetvdb', 2, 1, 't21', 'TVDB name', '2025-01-01', '');
        $this->providerEpisode(1, self::TVDB, 'thetvdb', 2, 2, 't22', 'Same Name', '2025-01-02', 'TVDB summary 22');
        $this->match($this->entryId(1, 2, 1), 'thetvdb', 't21');
        $this->match($this->entryId(1, 2, 2), 'thetvdb', 't22');
        $this->managerEntry($this->entryId(1, 2, 2), 'Same Name', '2020-02-02');
        $this->providerSeason(1, self::TVDB, 'thetvdb', 2, 'The Middle', 'TVDB season plot');
    }

    /**
     * TheTVDB won without the user's own key. A field another source holds identically goes as that
     * source's, and a field only TheTVDB holds, or one another source holds differently, stays out.
     */
    public function testTheTvdbWithoutTheUsersKeyGoesOnlyWhereAnotherSourceHoldsTheSameValue(): void
    {
        $this->precedence = self::TVDB_FIRST;
        $this->tvdbKey = '';

        $show = $this->answered();
        self::assertSame('Some Show', $show->title, "Sonarr holds TheTVDB's title, trimmed of its spaces.");
        self::assertSame(['Drama', 'Comedy'], $show->genres, "Sonarr lists TheTVDB's genres in another order.");
        self::assertNull($show->tagline, 'Only TheTVDB holds a tagline.');
        self::assertNull($show->summary, "Sonarr's plot is another text, so it does not take TheTVDB's place.");
        self::assertSame('Plex Studio', $show->studio, 'Plex won the studio.');
        self::assertSame('TV-14', $show->contentRating, 'Sonarr won the certification.');
        self::assertSame(['Summary', 'Tagline'], self::names($show->leftOut, 'own_key'));
        self::assertSame([null, null], [$show->season(2)->name, $show->season(2)->summary]);

        $episodes = $this->episodes(2);
        self::assertSame([null, 'Same Name'], [$episodes[0]->title, $episodes[1]->title], "TMDB's name of the first is another; Sonarr holds the second's.");
        self::assertSame(['Episode Name', 'Episode Release Date'], self::names($episodes[0]->leftOut, 'own_key'));
        $this->assertTheAnswerIsWhatTabularrShows(1);
    }

    /** With the user's own key, TheTVDB's text goes wherever it won. */
    public function testTheTvdbWithTheUsersKeyGoesWhereverItWon(): void
    {
        $this->precedence = self::TVDB_FIRST;
        $this->tvdbKey = 'the-users-key';
        $this->exec('UPDATE metadataprovider_titles SET own_key = 1, episodes_own_key = 1');

        $show = $this->answered();
        self::assertSame(['TVDB tagline', 'TVDB plot', 'The Middle', 'TVDB season plot'], [$show->tagline, $show->summary, $show->season(2)->name, $show->season(2)->summary]);
        self::assertSame('TVDB name', $this->episodes(2)[0]->title);
        self::assertSame([], $show->leftOut);
        $this->assertTheAnswerIsWhatTabularrShows(1);
    }

    /**
     * Sonarr ranks first in the shipped order, so its text goes. Where Sonarr has no episode,
     * TheTVDB ranks ahead of TMDB, so Tabularr shows TheTVDB's name, which stays out without the
     * user's key, and TMDB's other name does not take its place.
     */
    public function testSonarrWinsInTheShippedOrder(): void
    {
        $show = $this->answered();

        self::assertSame(['Some Show', 'Sonarr plot', 'TV-14'], [$show->title, $show->summary, $show->contentRating]);
        self::assertSame([null, 'Same Name'], [$this->episodes(2)[0]->title, $this->episodes(2)[1]->title]);
        $this->assertTheAnswerIsWhatTabularrShows(1);
    }

    /** A title whose own choices put TMDB first answers TMDB's text, as the Media page shows it. */
    public function testATitlesOwnChoicesDecide(): void
    {
        $this->exec("INSERT INTO media_title_metadata_choices (media_title_id, first_source, chosen_at) VALUES (1, 'themoviedb', '" . self::NOW . "')");

        $show = $this->answered();
        self::assertSame(['Some Show on TMDB', 'TMDB plot'], [$show->title, $show->summary]);
        self::assertSame('TMDB name 4', $this->episodes(2)[0]->title);
        $this->assertTheAnswerIsWhatTabularrShows(1);
    }

    /**
     * A lower TMDB connection that is off still holds a row of the series. The merge reads the
     * provider's lowest connection that is on, so Tabularr shows the newer connection's text and
     * episodes, and the answer is the same.
     */
    public function testALowerConnectionThatIsOffLeavesTheSeriesToTheNextOne(): void
    {
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = ' . self::TMDB);
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (6, 'tmdb-6', 'New TMDB', 'themoviedb')");
        $this->provider(1, 6, 'themoviedb', 'Some Show on the new TMDB', 'New plot', ownKey: 0);
        foreach (range(1, 5) as $n) {
            $this->providerEpisode(1, 6, 'themoviedb', 1, $n, (string) $n, 'New name ' . $n, '2024-01-0' . $n, 'New summary ' . $n);
        }
        $this->exec("INSERT INTO media_title_metadata_choices (media_title_id, first_source, chosen_at) VALUES (1, 'themoviedb', '" . self::NOW . "')");

        $show = $this->answered();
        self::assertSame(['Some Show on the new TMDB', 'New plot'], [$show->title, $show->summary]);
        self::assertSame('New name 4', $this->episodes(2)[0]->title);
        $this->assertTheAnswerIsWhatTabularrShows(1);
    }

    /**
     * When the only TMDB connection is off, TMDB gives the series nothing, so neither the Media page
     * nor the answer holds its text, and the next source in the title's order answers.
     */
    public function testAProviderWithNoConnectionOnGivesNothing(): void
    {
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = ' . self::TMDB);
        $this->exec("INSERT INTO media_title_metadata_choices (media_title_id, first_source, chosen_at) VALUES (1, 'themoviedb', '" . self::NOW . "')");

        $show = $this->answered();
        self::assertSame(['Some Show', 'Sonarr plot'], [$show->title, $show->summary]);
        self::assertNotSame('TMDB name 4', $this->episodes(2)[0]->title);
        $this->assertTheAnswerIsWhatTabularrShows(1);
    }

    /**
     * A Sonarr connection that is off gives the series nothing: the merge passes over its title and
     * its episodes, so neither the Media page nor the answer holds Sonarr's plot, certification, or
     * episode date. Its rows stay, so turning it on again gives them back without a request to it.
     */
    public function testAMediaManagerThatIsOffGivesNothingUntilItIsOnAgain(): void
    {
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = ' . self::SONARR);

        $show = $this->answered();
        self::assertNotSame('Sonarr plot', $show->summary);
        self::assertNull($show->contentRating, 'Only the Sonarr that is off holds a certification.');
        self::assertNotSame('2020-02-02', $this->episodes(2)[1]->date);
        $this->assertTheAnswerIsWhatTabularrShows(1);
        $stored = $this->rows('SELECT d.certification, s.value AS summary FROM media_title_details d LEFT JOIN shared_strings s ON s.id = d.summary_id WHERE d.media_title_id = 1')[0];
        self::assertSame([null, false], [$stored['certification'], $stored['summary'] === 'Sonarr plot'], 'The merge stored nothing of the Sonarr that is off.');
        self::assertNotSame('2020-02-02', $this->rows('SELECT release_date FROM media_entries WHERE id = ' . $this->entryId(1, 2, 2))[0]['release_date']);

        $this->exec('UPDATE connections SET enabled = 1 WHERE id = ' . self::SONARR);
        $show = $this->answered();
        self::assertSame(['Sonarr plot', 'TV-14'], [$show->summary, $show->contentRating]);
        $this->assertTheAnswerIsWhatTabularrShows(1);
    }

    /**
     * A Plex connection that is off gives the series nothing, so the studio only Plex held is gone
     * from the Media page and from the answer alike, and comes back when Plex is turned on again.
     */
    public function testAMediaServerThatIsOffGivesNothingUntilItIsOnAgain(): void
    {
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = ' . self::PLEX);

        self::assertNull($this->answered()->studio, 'Only the Plex that is off holds a studio.');
        $this->assertTheAnswerIsWhatTabularrShows(1);
        self::assertNull($this->rows('SELECT studio FROM media_title_details WHERE media_title_id = 1')[0]['studio']);

        $this->exec('UPDATE connections SET enabled = 1 WHERE id = ' . self::PLEX);
        self::assertSame('Plex Studio', $this->answered()->studio);
        $this->assertTheAnswerIsWhatTabularrShows(1);
    }

    /** A movie answers what the Media page shows for it, from Radarr and TMDB, and has no season. */
    public function testAMovieAnswersWhatTabularrShows(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, tmdb_id, created_at, updated_at) VALUES (7, 'Movie 7', '/movies/A Film (2001)', 'movie', 77, '" . self::NOW . "', '" . self::NOW . "')");
        $this->managerTitle(7, self::RADARR, 'radarr', ['title' => 'A Film', 'year' => 2001, 'certification' => 'PG-13', 'studio' => 'Radarr Studio']);
        $this->provider(7, self::TMDB, 'themoviedb', 'A Film on TMDB', 'TMDB film plot', ownKey: 0);
        $this->exec("UPDATE metadataprovider_titles SET tagline = 'A tagline', original_title = 'Un Film', genres_json = '[\"Thriller\"]' WHERE media_title_id = 7");

        $movie = $this->answered(7, movie: true);
        self::assertSame(['A Film', 'Un Film', 'TMDB film plot', 'A tagline', 'PG-13', ['Thriller'], 'Radarr Studio', 2001], [
            $movie->title, $movie->originalTitle, $movie->summary, $movie->tagline, $movie->contentRating, $movie->genres, $movie->studio, $movie->year,
        ]);
        self::assertSame([], $movie->seasons);
        $this->assertTheAnswerIsWhatTabularrShows(7, movie: true);
    }

    /**
     * The fields the Media page's column names are the fields the answer leaves out, for the title,
     * each season, and each episode, in one read of a page.
     */
    public function testTheColumnNamesWhatTheAnswerLeavesOut(): void
    {
        $this->precedence = self::TVDB_FIRST;
        self::assertTrue($this->merge()->mergeTitles([1])->isSuccess());
        $entries = [$this->entryId(1, 2, 1), $this->entryId(1, 2, 2)];

        $left = $this->texts()->leftOutOf([1], $entries)->getValue();

        self::assertSame(self::names($this->answered()->leftOut), self::names($left['titles'][1]));
        self::assertSame(self::names($this->episodes(2)[0]->leftOut), self::names($left['entries'][$entries[0]]));
        self::assertSame(['Season Name', 'Season Summary'], self::names($left['seasons'][1][2]));
    }

    /**
     * Compares every field of the answer with the value the merge stored: a field is either the
     * stored value, trimmed, or one the answer names as left out.
     */
    private function assertTheAnswerIsWhatTabularrShows(int $titleId, bool $movie = false): void
    {
        $merged = $this->merge()->mergeTitles([$titleId]);
        self::assertTrue($merged->isSuccess(), $merged->getMessage());
        $title = $this->answered($titleId, $movie);
        $stored = $this->rows('SELECT mt.title, mt.release_year, d.release_date, d.tagline, d.original_title, d.certification, d.genres_json, d.studio, s.value AS summary
              FROM media_titles mt LEFT JOIN media_title_details d ON d.media_title_id = mt.id LEFT JOIN shared_strings s ON s.id = d.summary_id WHERE mt.id = ' . $titleId)[0];
        $answered = [
            'Title'          => $title->title,
            'Original Title' => $title->originalTitle ?? (self::text($stored['original_title']) !== null && mb_strtolower((string) self::text($stored['original_title'])) === mb_strtolower((string) self::text($stored['title'])) ? self::text($stored['original_title']) : null),
            'Release Date'   => $title->date,
            'Release Year'   => $title->year === null ? null : (string) $title->year,
            'Summary'        => $title->summary,
            'Tagline'        => $title->tagline,
            'Certification'  => $title->contentRating,
            'Genres'         => $title->genres === [] ? null : $title->genres,
            'Studio'         => $title->studio,
        ];
        $shown = [
            'Title'          => self::text($stored['title']),
            'Original Title' => self::text($stored['original_title']),
            'Release Date'   => self::text($stored['release_date']),
            'Release Year'   => self::text($stored['release_year']),
            'Summary'        => self::text($stored['summary']),
            'Tagline'        => self::text($stored['tagline']),
            'Certification'  => self::text($stored['certification']),
            'Genres'         => Json::decodeArrayOrEmpty(RowCast::string($stored['genres_json'])) ?: null,
            'Studio'         => self::text($stored['studio']),
        ];
        $leftOut = self::names($title->leftOut);
        foreach ($shown as $field => $value) {
            self::assertSame(in_array($field, $leftOut, true) ? null : $value, $answered[$field], $field . ' of title ' . $titleId);
        }
        if ($movie) {
            return;
        }
        foreach ($this->rows('SELECT mv.number AS season, me.number, me.name, me.release_date, s.value AS summary FROM media_entries me JOIN media_volumes mv ON mv.id = me.media_volume_id
              LEFT JOIN shared_strings s ON s.id = me.summary_id WHERE me.media_title_id = ' . $titleId . ' ORDER BY mv.number, me.number') as $row) {
            $episode = array_find($this->episodes(RowCast::int($row['season'])), static fn(EpisodeText $one): bool => $one->number === RowCast::int($row['number']));
            self::assertNotNull($episode);
            $episodeLeftOut = self::names($episode->leftOut);
            foreach (['Episode Name' => [$row['name'], $episode->title], 'Episode Release Date' => [$row['release_date'], $episode->date], 'Episode Summary' => [$row['summary'], $episode->summary]] as $field => [$value, $answer]) {
                self::assertSame(in_array($field, $episodeLeftOut, true) ? null : self::text($value), $answer, $field . ' of S' . RowCast::int($row['season']) . 'E' . RowCast::int($row['number']));
            }
        }
    }

    private function answered(int $titleId = 1, bool $movie = false): SeriesText
    {
        $key = $movie ? $this->texts()->movie($titleId)->getValue() : $this->texts()->series($titleId)->getValue();
        self::assertInstanceOf(SeriesKey::class, $key);
        $text = $this->texts()->text($key, $movie)->getValue();
        self::assertInstanceOf(SeriesText::class, $text);

        return $text;
    }

    /** @return list<EpisodeText> */
    private function episodes(int $season): array
    {
        $key = $this->texts()->series(1)->getValue();
        self::assertInstanceOf(SeriesKey::class, $key);

        return $this->texts()->season($key, $season)->getValue();
    }

    /** @param array<string, string|int> $values */
    private function managerTitle(int $titleId, int $connectionId, string $service, array $values): void
    {
        $columns = ['media_title_id' => $titleId, 'connection_id' => $connectionId, 'service' => "'{$service}'", 'created_at' => "'" . self::NOW . "'", 'updated_at' => "'" . self::NOW . "'"];
        foreach ($values as $column => $value) {
            $columns[$column] = is_string($value) ? "'" . str_replace("'", "''", $value) . "'" : (string) $value;
        }
        $this->exec('INSERT INTO mediamanager_titles (' . implode(', ', array_keys($columns)) . ') VALUES (' . implode(', ', $columns) . ')');
    }

    private function managerEntry(int $entryId, string $name, string $date): void
    {
        $this->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, title, release_date, created_at, updated_at)
            VALUES ({$entryId}, 1, 'sonarr', '{$name}', '{$date}', '" . self::NOW . "', '" . self::NOW . "')");
    }

    /** @param array<string, string> $values */
    private function serverTitle(int $titleId, array $values): void
    {
        $columns = ['media_title_id' => (string) $titleId, 'connection_id' => (string) self::PLEX, 'service' => "'plex'", 'remote_id' => "'p{$titleId}'", 'library_type' => "'series'",
            'created_at' => "'" . self::NOW . "'", 'updated_at' => "'" . self::NOW . "'"];
        foreach ($values as $column => $value) {
            $columns[$column] = "'" . $value . "'";
        }
        $this->exec('INSERT INTO mediaserver_titles (' . implode(', ', array_keys($columns)) . ') VALUES (' . implode(', ', $columns) . ')');
    }

    private static function text(mixed $value): ?string
    {
        $text = trim(RowCast::string($value));

        return $text === '' ? null : $text;
    }

    /**
     * The names of the fields left out, for one reason or for any.
     *
     * @param list<LeftOut> $leftOut
     * @return list<string>
     */
    private static function names(array $leftOut, ?string $reason = null): array
    {
        $names = array_map(static fn(LeftOut $one): string => $one->field, array_filter($leftOut, static fn(LeftOut $one): bool => $reason === null || $one->reason->value === $reason));
        sort($names);

        return $names;
    }
}
