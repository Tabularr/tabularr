<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\MediaCopyValues;
use App\Web\Repositories\MediaCopyRow;
use App\Web\Repositories\MediaCopyTitle;
use PHPUnit\Framework\TestCase;

/** What each title and MusicBrainz row of the right-click Copy submenu copies, per kind of title. */
final class MediaCopyValuesTest extends TestCase
{
    public function testAnEpisodeCopiesItsTitleCodeAndName(): void
    {
        $payload = MediaCopyValues::payload(
            [new MediaCopyRow('file:7', 1, [['volume' => 1, 'number' => 9, 'name' => 'The We We Are']])],
            [1 => self::severance()],
            [1 => [['connection_id' => 3, 'name' => 'Sonarr Main', 'type' => 'sonarr']]],
            [1],
        );

        self::assertSame([[
            'key' => 'file:7',
            'title_id' => 1,
            'values' => [
                'title' => 'Severance',
                'title_year' => 'Severance (2022)',
                'title_code' => 'Severance S01E09',
                'entry_title' => 'The We We Are',
                'musicbrainz_release_link' => '',
                'musicbrainz_release_group_link' => '',
                'musicbrainz_artist_link' => '',
                'musicbrainz_track_link' => '',
            ],
        ]], $payload['rows']);
        self::assertSame([['id' => 1, 'name' => 'Severance', 'path' => '/tv/Severance (2022)',
            'edit_connections' => [['connection_id' => 3, 'name' => 'Sonarr Main', 'type' => 'sonarr']], 'episode_orders' => true, 'matches' => true]], $payload['titles']);
        self::assertSame('Episode', $payload['member']);
        self::assertSame(MediaCopyValues::VALUE_KEYS, array_keys($payload['rows'][0]['values']));
    }

    /** A file of two episodes copies both numbers and both names. */
    public function testADoubleEpisodeCopiesItsRangeAndBothNames(): void
    {
        $values = MediaCopyValues::payload(
            [new MediaCopyRow('file:8', 1, [
                ['volume' => 2, 'number' => 2, 'name' => 'Part One'],
                ['volume' => 2, 'number' => 3, 'name' => 'Part Two'],
            ])],
            [1 => self::severance()],
        )['rows'][0]['values'];

        self::assertSame('Severance S02E02-E03', $values['title_code']);
        self::assertSame('Part One / Part Two', $values['entry_title']);
    }

    /** A movie has no code or episode, and a title without a year copies no year. */
    public function testAMovieWithoutYearCopiesOnlyItsTitle(): void
    {
        $payload = MediaCopyValues::payload(
            [new MediaCopyRow('folder:/movies/Film', 2, [])],
            [2 => new MediaCopyTitle(2, 'Film', 0, 'movie', '/movies/Film', '', '', '')],
        );

        self::assertSame(
            ['title' => 'Film', 'title_year' => '', 'title_code' => '', 'entry_title' => '',
                'musicbrainz_release_link' => '', 'musicbrainz_release_group_link' => '', 'musicbrainz_artist_link' => '', 'musicbrainz_track_link' => ''],
            $payload['rows'][0]['values'],
        );
        self::assertSame([], $payload['titles'][0]['edit_connections']);
        self::assertTrue($payload['titles'][0]['matches'], 'A movie has metadata provider matches.');
    }

    /** A track copies its name under the word Track, and an album has no code. */
    public function testATrackCopiesItsNameAndNoCode(): void
    {
        $payload = MediaCopyValues::payload(
            [new MediaCopyRow('file:9', 3, [['volume' => 1, 'number' => 3, 'name' => 'Alamat']])],
            [3 => new MediaCopyTitle(3, 'Destino', 2025, 'album', '/music/Destino', '', '', '')],
        );
        self::assertFalse($payload['titles'][0]['matches'], 'An album has no metadata provider matches.');

        self::assertSame('', $payload['rows'][0]['values']['title_code']);
        self::assertSame('Alamat', $payload['rows'][0]['values']['entry_title']);
        self::assertSame('Destino (2025)', $payload['rows'][0]['values']['title_year']);
        self::assertSame('Track', $payload['member']);
    }

    /**
     * A track copies the MusicBrainz links of its album and its own track page, and the album's
     * folder the album's links alone. A release the album lacks copies nothing.
     */
    public function testATrackCopiesItsMusicBrainzLinks(): void
    {
        $album = new MediaCopyTitle(3, 'Destino', 2025, 'album', '/music/Destino', '', '', '', 'artist-id', 'group-id', '');
        $rows = MediaCopyValues::payload(
            [
                new MediaCopyRow('file:9', 3, [['volume' => 1, 'number' => 3, 'name' => 'Alamat']], ['track-id']),
                new MediaCopyRow('folder:/music/Destino', 3, []),
            ],
            [3 => $album],
        )['rows'];

        self::assertSame([
            'musicbrainz_release_link' => '',
            'musicbrainz_release_group_link' => 'https://musicbrainz.org/release-group/group-id',
            'musicbrainz_artist_link' => 'https://musicbrainz.org/artist/artist-id',
            'musicbrainz_track_link' => 'https://musicbrainz.org/track/track-id',
        ], array_slice($rows[0]['values'], 4));
        self::assertSame('', $rows[1]['values']['musicbrainz_track_link']);
        self::assertSame('https://musicbrainz.org/artist/artist-id', $rows[1]['values']['musicbrainz_artist_link']);
    }

    /** Rows of two titles keep their order, each title is listed once, and a row with no title read is left out. */
    public function testRowsOfSeveralTitlesKeepTheirOrder(): void
    {
        $payload = MediaCopyValues::payload(
            [
                new MediaCopyRow('file:1', 1, [['volume' => 1, 'number' => 1, 'name' => 'Good News']]),
                new MediaCopyRow('file:2', 2, []),
                new MediaCopyRow('file:3', 1, [['volume' => 1, 'number' => 2, 'name' => 'Half Loop']]),
                new MediaCopyRow('file:4', 9, []),
            ],
            [1 => self::severance(), 2 => new MediaCopyTitle(2, 'Film', 2001, 'movie', '/movies/Film', '', '603', '')],
        );

        self::assertSame(['file:1', 'file:2', 'file:3'], array_column($payload['rows'], 'key'));
        self::assertSame([1, 2], array_column($payload['titles'], 'id'));
        self::assertSame(['Severance S01E01', '', 'Severance S01E02'], array_map(static fn(array $row): string => $row['values']['title_code'], $payload['rows']));
        self::assertSame('Episode', $payload['member']);
    }

    /** Names of episodes and of tracks together are named for episodes, and a movie's empty name counts for neither. */
    public function testEpisodesAndTracksTogetherAreWordedAsEpisodes(): void
    {
        $album = new MediaCopyTitle(3, 'Destino', 2025, 'album', '/music/Destino', '', '', '');
        $movie = new MediaCopyTitle(2, 'Film', 2001, 'movie', '/movies/Film', '', '', '');
        $track = new MediaCopyRow('file:9', 3, [['volume' => 1, 'number' => 1, 'name' => 'LuzViMinda']]);

        self::assertSame('Episode', MediaCopyValues::payload(
            [$track, new MediaCopyRow('file:1', 1, [['volume' => 1, 'number' => 1, 'name' => 'Good News']])],
            [1 => self::severance(), 3 => $album],
        )['member']);
        self::assertSame('Track', MediaCopyValues::payload([new MediaCopyRow('file:2', 2, []), $track], [2 => $movie, 3 => $album])['member']);
    }

    private static function severance(): MediaCopyTitle
    {
        return new MediaCopyTitle(1, 'Severance', 2022, 'series', '/tv/Severance (2022)', '371980', '95396', 'tt11280740');
    }
}
