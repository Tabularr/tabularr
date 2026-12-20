<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\NfoSourceText;
use App\Web\Presenters\StatusTone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The sentences the Sources tab says of NFO files, one per state. */
final class NfoSourceTextTest extends TestCase
{
    /**
     * @param array<string, mixed> $file
     * @param list<string> $expected
     */
    #[DataProvider('files')]
    public function testAFilesSentences(array $file, array $expected): void
    {
        self::assertSame($expected, array_column(NfoSourceText::file($file + ['file_name' => 'tvshow.nfo']), 'text'));
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>}> */
    public static function files(): iterable
    {
        yield 'read' => [['status_json' => '["read"]'], []];
        yield 'not an nfo' => [['status_json' => '["not_nfo"]'], []];
        yield 'not read yet' => [['status_json' => null], []];
        yield 'written' => [['status_json' => '["written"]'], ['Tabularr wrote tvshow.nfo, and other sources have all its values.']];
        yield 'locked' => [['status_json' => '["read","locked"]'], ['tvshow.nfo is marked locked, which asks tools to leave it as it is.']];
        yield 'numbers' => [
            self::blocks([[1, 13, null, 0, null]], [[2, 1, 7]]),
            ['The NFO file says S01E13 and its video\'s name says S02E01, so it gives no values.'],
        ];
        yield 'no block of a video of two episodes is right' => [
            self::blocks([[1, 8, null, 0, null], [1, 9, null, 0, null]], [[1, 2, 7], [1, 3, 8]]),
            ['The NFO file says S01E08-E09 and its video\'s name says S01E02-E03, so it gives no values.'],
        ];
        yield 'the second block alone is wrong' => [
            self::blocks([[1, 2, null, 1, 7], [1, 9, null, 0, null]], [[1, 2, 7], [1, 3, 8]]),
            ['The NFO file says S01E09 where its video\'s name says S01E03, so it gives no values for that episode.'],
        ];
        yield 'the first block alone is wrong, with a season more' => [
            self::blocks([[2, 24, null, 0, null], [2, 1, null, 1, 8]], [[1, 24, 7], [2, 1, 8]]),
            ['The NFO file says S02E24 where its video\'s name says S01E24, so it gives no values for that episode.'],
        ];
        yield 'a block more than the video has episodes' => [
            self::blocks([[1, 2, null, 1, 7], [1, 3, null, 0, null]], [[1, 2, 7]]),
            ['The NFO file also says S01E03, which its video\'s name does not, so it gives no values for that episode.'],
        ];
        yield 'one right block that speaks of two episodes, and a wrong one' => [
            self::blocks([[1, 2, 3, 1, 7], [1, 9, null, 0, null]], [[1, 2, 7], [1, 3, 8], [1, 4, 9]]),
            ['The NFO file says S01E09 where its video\'s name says S01E04, so it gives no values for that episode.'],
        ];
        yield 'numbers of a video with none' => [['status_json' => '["numbers_differ"]'], ['tvshow.nfo holds another episode number than its video\'s name, so it gives no values.']];
        yield 'unreadable' => [
            ['status_json' => '["unreadable"]', 'state_kind' => 'unreadable', 'problem_kind' => 'unfinished', 'problem_line' => 14],
            ['tvshow.nfo could not be read, at line 14. The file ends before its last tag is closed.'],
        ];
        yield 'too large' => [['status_json' => '["unreadable"]', 'state_kind' => 'too_large'], ['tvshow.nfo could not be read. The file is too large.']];
        yield 'wrong root' => [['status_json' => '["unreadable"]', 'state_kind' => 'wrong_root'], ['tvshow.nfo could not be read. The file speaks of something else than its place and name say.']];
    }

    /**
     * @param list<array{int, int, int|null, int, int|null}> $blocks The season, the episode, the last episode, whether it fits, and the entry of each.
     * @param list<array{int, int, int}> $episodes The season, the number, and the entry of each of the video's.
     * @return array<string, mixed>
     */
    private static function blocks(array $blocks, array $episodes): array
    {
        return ['status_json' => '["numbers_differ"]', 'blocks' => json_encode($blocks), 'episodes' => json_encode($episodes)];
    }

    /**
     * @param array<string, mixed> $file
     * @param list<string> $expected
     */
    #[DataProvider('artists')]
    public function testAnArtistsFileThatIsNotUsedSaysWhy(array $file, array $expected): void
    {
        self::assertSame($expected, array_column(NfoSourceText::artist($file + ['file_name' => 'artist.nfo', 'name' => 'Kelp', 'status_json' => '["read"]']), 'text'));
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>}> */
    public static function artists(): iterable
    {
        yield 'joined by its ID' => [['join_kind' => 'musicbrainz', 'is_winner' => 1], []];
        yield 'joined by its name' => [['join_kind' => 'name', 'is_winner' => 1], []];
        yield 'not asked yet' => [['join_kind' => null], []];
        yield 'another file speaks' => [['join_kind' => 'name', 'is_winner' => 0], ['Another artist.nfo speaks for Kelp, so this one is not used.']];
        yield 'another file of another ID speaks' => [['join_kind' => 'musicbrainz', 'is_winner' => 0, 'musicbrainz_artist_id' => 'a', 'winner_artist_id' => 'b'], ['Another artist.nfo speaks for Kelp, so this one is not used.']];
        yield 'another file of the same ID speaks' => [['join_kind' => 'musicbrainz', 'is_winner' => 0, 'musicbrainz_artist_id' => 'abc', 'winner_artist_id' => 'ABC'], []];
        yield 'nobody' => [['join_kind' => 'unknown'], ['No artist here is called Kelp, so artist.nfo is not used.']];
        yield 'nobody, and no name' => [['join_kind' => 'unknown', 'name' => null], ['No artist here is the one it names, so artist.nfo is not used.']];
        yield 'several' => [['join_kind' => 'several'], ['More than one artist here is called Kelp, so artist.nfo is not used.']];
        yield 'another ID' => [['join_kind' => 'other_id'], ['Kelp has another MusicBrainz ID here than in artist.nfo, so the file is not used.']];
        yield 'written' => [['join_kind' => 'written', 'status_json' => '["written"]'], ['Tabularr wrote artist.nfo, and other sources have all its values.']];
        yield 'unreadable' => [['join_kind' => null, 'status_json' => '["unreadable"]', 'state_kind' => 'wrong_root'], ['artist.nfo could not be read. The file speaks of something else than its place and name say.']];
    }

    /** Two libraries, or a copy in an album's folder, give one artist two files, and nothing is wrong. */
    public function testAnotherFileThatSpeaksIsNoWarning(): void
    {
        $lines = NfoSourceText::artist(['file_name' => 'artist.nfo', 'name' => 'Kelp', 'status_json' => '["read"]', 'join_kind' => 'name', 'is_winner' => 0]);

        self::assertSame([StatusTone::Neutral], array_column($lines, 'tone'));
    }

    public function testAnAlbumsIdsThatAreNotUsedSayWhy(): void
    {
        $conflict = static fn(string $field, string $source): array => ['field' => $field, 'source' => $source, 'file' => 'a', 'other' => 'b'];
        self::assertSame(
            [
                'The IDs of album.nfo are not used, because its MusicBrainz artist ID is not the one Lidarr gives.',
                'The IDs of album.nfo are not used, because its MusicBrainz release group ID is not the one in the tracks\' tags.',
            ],
            array_column(NfoSourceText::albumIds('album.nfo', [$conflict('musicbrainz_artist_id', 'lidarr'), $conflict('musicbrainz_release_group_id', 'tags')]), 'text'),
        );
        self::assertSame([], NfoSourceText::albumIds('album.nfo', []));
    }

    public function testAReleaseAnotherAlbumOfAnotherTitleOrOtherTagsNamesSaysWhich(): void
    {
        $conflict = static fn(string $source): array => ['field' => 'musicbrainz_release_id', 'source' => $source, 'file' => 'a', 'other' => 'Let It Be'];
        self::assertSame(
            [
                'The IDs of album.nfo are not used, because the NFO file of Let It Be names the same MusicBrainz release, and the two albums have other titles.',
                'The IDs of album.nfo are not used, because the NFO file of Let It Be names the same MusicBrainz release, and the two albums\' tracks name other releases.',
            ],
            array_column(NfoSourceText::albumIds('album.nfo', [$conflict('album_title'), $conflict('album_tags')]), 'text'),
        );
    }

    public function testASeriesSaysHowManyEpisodesTakeValuesAndWhichFilesGiveNone(): void
    {
        $lines = NfoSourceText::series(['episodes' => 37, 'speaking' => 34, 'written' => 0, 'differ' => 2, 'unreadable' => 1], 41);

        self::assertSame([
            '34 of 37 episodes take values from an NFO file.',
            '2 NFO files hold another episode number than their video\'s name, so they give no values.',
            '1 NFO file could not be read.',
        ], array_column($lines, 'text'));
        self::assertSame([StatusTone::Success, StatusTone::Warning, StatusTone::Warning], array_column($lines, 'tone'));
        self::assertSame('', $lines[0]['href']);
        self::assertStringContainsString(rawurlencode('"values":["numbers_differ"]'), $lines[1]['href']);
        // The title's id, because a folder's name may not be UTF-8 and the rule's JSON cannot hold one.
        self::assertStringStartsWith('/media/title/41?', $lines[2]['href']);
        self::assertStringContainsString('library_ids=__all__', $lines[2]['href']);
        self::assertStringNotContainsString('title_path', $lines[2]['href']);
    }

    public function testOneOfEachIsSingular(): void
    {
        self::assertSame([
            '1 of 1 episode takes values from an NFO file.',
            'Tabularr wrote 1 episode NFO file. Other sources have all its values.',
            '1 NFO file holds another episode number than its video\'s name, so it gives no values.',
        ], array_column(NfoSourceText::series(['episodes' => 1, 'speaking' => 1, 'written' => 1, 'differ' => 1, 'unreadable' => 0], 41), 'text'));
        self::assertSame([], NfoSourceText::series(['episodes' => 3, 'speaking' => 0, 'written' => 0, 'differ' => 0, 'unreadable' => 0], 41));
    }

    public function testAFileTabularrWroteNamesWhatComesFromIt(): void
    {
        $row = ['file_name' => 'tvshow.nfo', 'status_json' => '["written"]'];

        self::assertSame(['Tabularr wrote tvshow.nfo. Tagline comes from it, because no other source has it.'], array_column(NfoSourceText::file($row, ['tagline']), 'text'));
        self::assertSame(
            ['Tabularr wrote tvshow.nfo. Plot, Genres, IMDb Rating, and Season 1 Plot come from it, because no other source has them.'],
            array_column(NfoSourceText::file($row, ['plot', 'genre', 'rating:imdb', 'seasonplot:1']), 'text'),
        );
        self::assertStringContainsString('and 4 more come from it', NfoSourceText::file($row, array_map(static fn(int $season): string => 'seasonplot:' . $season, range(1, 12)))[0]['text']);
        $counts = ['episodes' => 3, 'speaking' => 0, 'written' => 3, 'differ' => 0, 'unreadable' => 0];
        self::assertSame(
            [
                ['Tabularr wrote 3 episode NFO files. 2 episodes take values from their files that no other source has.'],
                ['Tabularr wrote 3 episode NFO files. 1 episode takes values from its file that no other source has.'],
            ],
            [array_column(NfoSourceText::series($counts, 1, 2), 'text'), array_column(NfoSourceText::series($counts, 1, 1), 'text')],
        );
    }
}
